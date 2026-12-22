<?php

namespace Kanboard\Plugin\Footfall\Model;

use Kanboard\Core\Base;
use RuntimeException;
use Throwable;

final class Maintenance extends Base
{
    public function claimPageRun(int $now): bool
    {
        if (isset($this->container['foreman'])) {
            return false;
        }

        $state = $this->footfallState;
        $old = $state->get('maintain_at', '0');
        return $now - (int) $old > 600 && $state->compareAndSet('maintain_at', $old, (string) $now, missing: '0');
    }

    public function countryCheckInBackoff(): bool
    {
        // The installer retains its last message after a successful retry but clears the backoff.
        $stored = json_decode($this->footfallState->get('geo_state'), true);
        return ($stored['retry_at'] ?? 0) > 0;
    }

    public function run(int $deadline): array
    {
        try {
            $paths = $this->footfallGeoPaths;
            $path = $paths->maintenanceLock();
            if (($lock = $paths->openLock($path)) === false) {
                throw new RuntimeException();
            }
            try {
                $wouldBlock = 0;
                if (!flock($lock, LOCK_EX | LOCK_NB, $wouldBlock)) {
                    if ($wouldBlock) {
                        return ['status' => 'done', 'summary' => 'busy'];
                    }
                    throw new RuntimeException();
                }
                if (!$paths->lockStillCurrent($lock, $path)) {
                    return ['status' => 'done', 'summary' => 'busy'];
                }

                return $this->maintain($deadline);
            } finally {
                fclose($lock);
            }
        } catch (Throwable $exception) {
            return ['status' => 'failed', 'summary' => $exception::class];
        }
    }

    private function maintain(int $deadline): array
    {
        $now = time();
        $stats = $this->footfallStats->maintain($now, $deadline);
        if ($stats['status'] !== 'more' && time() < $deadline) {
            try {
                $this->footfallWeekly->run($now);
            } catch (Throwable $error) {
                $this->logger->error('Footfall: weekly email: '.$error->getMessage());
            }
        }
        $installer = $this->footfallInstaller;
        $geo = $installer->checkForUpdate(deadline: $deadline);

        // The page fallback reserves its two seconds for stats and the update check.
        if ($deadline - $now > Limits::GEO_MIN_BUDGET) {
            while ($geo['status'] === 'running' && $deadline - time() >= Limits::GEO_MIN_BUDGET) {
                $next = $installer->tick($deadline);
                if ($next === $geo) {
                    break;
                }
                $geo = $next;
            }
        }

        $outcome = match (true) {
            $geo['status'] === 'running' => 'installing ('.$geo['step'].')',
            !$geo['has_live'] => 'not installed',
            $geo['checked_at'] === 0 || $this->countryCheckInBackoff() => 'checking',
            default => 'up to date',
        };

        return [
            'status' => $stats['status'] === 'more' || $geo['status'] === 'running' ? 'more' : 'done',
            'summary' => rtrim($stats['summary'], '.').'; country database: '.$outcome,
        ];
    }
}
