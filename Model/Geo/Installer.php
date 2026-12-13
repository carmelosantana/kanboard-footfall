<?php

namespace Kanboard\Plugin\Footfall\Model\Geo;

use Kanboard\Core\Base;
use Kanboard\Plugin\Footfall\Model\Limits;
use RuntimeException;

final class Installer extends Base
{
    public const STEPS = ['preflight', 'download', 'decompress', 'verify', 'activate'];

    private const STORED_STATE = [
        'status' => 'idle', 'step' => '', 'bytes' => 0, 'total' => 0, 'message' => '',
        'build_epoch' => 0, 'database_type' => '', 'checked_at' => 0, 'installed_at' => 0,
    ];

    public const PUBLIC_STATE = self::STORED_STATE + [
        'selected' => 'dbip', 'active' => 'off', 'has_prev' => false, 'has_live' => false,
    ];

    private const PRIVATE_STATE = [
        'source' => '', 'url' => '', 'etag' => '', 'modified' => '', 'sha256' => '',
        'activating' => false, 'restart_head' => false, 'fallback_for' => '',
        'candidate_build_epoch' => null, 'candidate_database_type' => null,
        'live_source' => '', 'live_etag' => '', 'live_modified' => '',
        'prev_source' => '', 'prev_etag' => '', 'prev_modified' => '',
        'skip_etag' => '', 'skip_modified' => '',
        'retry_at' => 0, 'failures' => 0,
    ];

    public function state(): array
    {
        $paths = $this->footfallGeoPaths;
        return array_intersect_key($this->read(), self::STORED_STATE) + [
            'selected' => $this->selected(),
            'active' => $this->active(),
            'has_prev' => $this->hasFile($paths->prev()),
            'has_live' => $this->hasFile($paths->live()),
        ];
    }

    public function choose(string $source, bool $install = false): bool
    {
        if (!in_array($source, Sources::IDS, true)) {
            return false;
        }

        $install = $install && $this->isDatabase($source);
        return $this->locked(function () use ($source, $install): bool {
            $paths = $this->footfallGeoPaths;
            $state = $this->read();
            if ($state['status'] === 'running' && ($state['source'] !== $source || $source !== $this->selected())) {
                if (!$this->discard($paths->part(), $paths->candidate())) {
                    return false;
                }
                $state = array_replace($state, [
                    'status' => 'idle', 'step' => '', 'message' => '', 'bytes' => 0, 'total' => 0,
                    'activating' => false, 'restart_head' => false,
                ]);
                $this->save($state);
            }

            if (!$this->isDatabase($source)) {
                $this->store('geo_active', $source);
                $this->save(array_replace($state, ['status' => 'idle', 'step' => '', 'message' => '']));
            }
            $this->store('geo_source', $source);
            if ($install) {
                $this->begin($state, $source);
            }
            return true;
        }, false, ensure: !$install);
    }

    public function start(bool $resume = false): array
    {
        $this->locked(function () use ($resume): void {
            $state = $this->read();
            $retrying = $resume && $state['status'] === 'failed' && $this->isDatabase($state['source']);
            $source = $retrying ? $state['source'] : $this->selected();
            if ($this->isDatabase($source)) {
                $this->begin($state, $source);
            }
        }, ensure: false);
        return $this->state();
    }

    public function tick(int $deadline): array
    {
        $this->locked(function () use ($deadline): void {
            $state = $this->read();
            if ($state['status'] !== 'running' || $deadline - $this->now() < Limits::GEO_MIN_BUDGET) {
                return;
            }

            if ($state['step'] !== 'preflight' && !$this->footfallGeoPaths->ensure()) {
                $this->fail($state, t('The country database folder must belong to the web server user and be private (0700).'), cleanup: false);
                return;
            }

            match ($state['step']) {
                'preflight' => $this->preflight($state, $deadline),
                'download' => $this->download($state, $deadline),
                'decompress' => $this->decompress($state),
                'verify' => $this->verify($state, $deadline),
                'activate' => $this->activate($state),
                default => $this->fail($state, t('Start the country database install again.')),
            };
        }, ensure: false, recover: false);
        return $this->state();
    }

    public function rollback(): bool
    {
        return $this->locked(function (): bool {
            $paths = $this->footfallGeoPaths;
            $state = $this->read();
            if (!$this->hasFile($paths->prev()) || !$this->hasFile($paths->live())) {
                return false;
            }

            try {
                $metadata = $this->openDatabase($paths->prev())->metadata();
            } catch (RuntimeException) {
                return false;
            }

            $temp = $paths->rollbackTemp();
            if ($this->hasFile($temp) || !$this->renameFile($paths->live(), $temp)) {
                return false;
            }
            if (!$this->renameFile($paths->prev(), $paths->live())) {
                $this->renameFile($temp, $paths->live());
                return false;
            }
            if (!$this->renameFile($temp, $paths->prev())) {
                if ($this->renameFile($paths->live(), $paths->prev())) {
                    $this->renameFile($temp, $paths->live());
                }
                return false;
            }

            $state['live_source'] = $state['live_source'] ?: $this->active();
            foreach (['source', 'etag', 'modified'] as $field) {
                [$state['live_'.$field], $state['prev_'.$field]] = [$state['prev_'.$field], $state['live_'.$field]];
            }
            $this->footfallLookup->clearReader();
            $this->store('geo_active', $state['live_source'] ?: $this->active());
            $this->discard($paths->part(), $paths->candidate());
            $this->save(array_replace($state, [
                'status' => 'installed', 'step' => '', 'message' => '', 'bytes' => 0, 'total' => 0,
                'installed_at' => $this->now(), 'checked_at' => $this->now(), 'retry_at' => 0, 'failures' => 0,
                'build_epoch' => $metadata['build_epoch'], 'database_type' => $metadata['database_type'],
                'skip_etag' => $state['prev_etag'], 'skip_modified' => $state['prev_modified'],
            ]));
            return true;
        }, false);
    }

    public function remove(): void
    {
        $this->locked(function (): void {
            $paths = $this->footfallGeoPaths;
            if (!$this->discard($paths->part(), $paths->candidate(), $paths->previousCopy(), $paths->rollbackTemp(), $paths->prev(), $paths->live())) {
                throw new RuntimeException('Could not remove the country database files');
            }
            $this->footfallLookup->clearReader();
            $this->store('geo_source', 'off');
            $this->store('geo_active', 'off');
            $this->save(self::STORED_STATE + self::PRIVATE_STATE);
        }, recover: false);
    }

    public function checkForUpdate(bool $force = false, ?int $deadline = null): array
    {
        $this->locked(function () use ($force, $deadline): void {
            $state = $this->read();
            $active = $this->active();
            $now = $this->now();
            $nextCheck = $state['failures'] > 0 ? $state['retry_at'] : $state['checked_at'] + 86400;
            if (!$this->isDatabase($active) || !$this->hasFile($this->footfallGeoPaths->live())
                || $state['status'] === 'running'
                || (!$force && $now < $nextCheck)) {
                return;
            }

            $budget = $deadline === null ? Limits::GEO_HEAD_SECONDS : $deadline - $now;
            if ($budget < Limits::GEO_MIN_BUDGET) {
                return;
            }
            $url = Sources::urls($active, $now)[0];
            $head = $this->footfallFetcher->head($url, min(Limits::GEO_HEAD_SECONDS, $budget));
            $state['checked_at'] = $now;
            if ($head['status'] === 200) {
                $matchesLive = $head['etag'] === $state['live_etag'] && $head['modified'] === $state['live_modified'];
                $matchesSkipped = $head['etag'] !== ''
                    ? $head['etag'] === $state['skip_etag']
                    : $head['modified'] !== '' && $head['modified'] === $state['skip_modified'];
                if (!$matchesLive && !$matchesSkipped) {
                    $this->begin($state, $active);
                    return;
                }
                $state = $this->resetBackoff($state);
            } elseif ($active === 'dbip' && $head['status'] === 404) {
                $state = $this->resetBackoff($state);
            } else {
                $state = $this->recordBackoff($state);
                $state['message'] = t('Could not check for a country database update. Try again later.');
            }
            $this->save($state);
        });
        return $this->state();
    }

    private function begin(array $state, string $source): void
    {
        if ($state['status'] === 'running' && $state['source'] === $source) {
            return;
        }
        $this->save(array_replace($state, [
            'status' => 'running', 'step' => 'preflight', 'source' => $source,
            'sha256' => '', 'message' => '', 'activating' => false, 'restart_head' => false, 'fallback_for' => '',
            'candidate_build_epoch' => null, 'candidate_database_type' => null,
            'skip_etag' => '', 'skip_modified' => '',
        ]));
    }

    private function preflight(array $state, int $deadline): void
    {
        $paths = $this->footfallGeoPaths;
        $fetcher = $this->footfallFetcher;
        if (!$paths->ensure()) {
            $this->fail($state, t('The country database folder must belong to the web server user and be private (0700).'), cleanup: false);
            return;
        }
        if (is_callable([$fetcher, 'available']) && !$fetcher->available()) {
            $this->fail($state, t('Enable the PHP curl extension to download the country database.'));
            return;
        }
        if (@disk_free_space($paths->dir()) < Limits::GEO_FREE_MIN) {
            $this->fail($state, t('Free at least 64 MB on the country database disk.'));
            return;
        }

        $urls = $state['restart_head'] ? [$state['url']] : Sources::urls($state['source'], $this->now());
        if (count($urls) > 1 && $urls[0] === $state['fallback_for']) {
            array_shift($urls);
        }
        foreach ($urls as $index => $url) {
            $budget = $deadline - $this->now();
            if ($budget < Limits::GEO_MIN_BUDGET) {
                return;
            }
            if (!Sources::allowed($url)) {
                break;
            }
            $head = $fetcher->head($url, min(Limits::GEO_HEAD_SECONDS, $budget));
            if ($head['status'] === 404 && isset($urls[$index + 1])) {
                $state['fallback_for'] = $url;
                $this->save($state);
                continue;
            }
            if ($head['status'] !== 200) {
                break;
            }

            if ($head['length'] > Limits::GEO_DOWNLOAD_MAX) {
                $this->discard($paths->part());
                $this->fail($state, t('The country database download exceeds the size limit.'));
                return;
            }

            $changed = $url !== $state['url'] || $head['etag'] !== $state['etag'] || $head['modified'] !== $state['modified'];
            if ($changed && !$this->discard($paths->part())) {
                $this->fail($state, t('Could not clear the old country database download. Check folder permissions.'));
                return;
            }
            if (!$this->discard($paths->candidate())) {
                $this->fail($state, t('Could not clear the old country database candidate. Check folder permissions.'));
                return;
            }
            $this->save(array_replace($state, [
                'step' => 'download', 'url' => $url, 'etag' => $head['etag'], 'modified' => $head['modified'],
                'total' => $head['length'], 'bytes' => $this->partSize(), 'restart_head' => false, 'fallback_for' => '',
            ]));
            return;
        }

        $this->fail($state, t('Could not reach the country database download. Check the server connection and retry.'));
    }

    private function download(array $state, int $deadline): void
    {
        $part = $this->footfallGeoPaths->part();
        $url = $state['url'];
        if (!Sources::allowed($url)) {
            $this->fail($state, t('Start again to refresh the country database download URL.'));
            return;
        }

        while (($budget = $deadline - $this->now()) >= Limits::GEO_MIN_BUDGET) {
            $offset = $this->partSize();
            $state['bytes'] = $offset;
            if ($this->tooLarge($offset, $state['total'])) {
                $this->badDownload($state);
                return;
            }
            if ($state['total'] > 0 && $offset === $state['total']) {
                $state['step'] = 'decompress';
                $this->save($state);
                return;
            }

            $response = $this->footfallFetcher->download(
                $url, $part, $offset, $state['etag'] ?: $state['modified'],
                min(Limits::GEO_TICK_SECONDS, $budget), Limits::GEO_DOWNLOAD_MAX
            );
            $size = $this->partSize();
            $status = $response['status'];
            $start = $response['start'];
            $total = $response['total'];
            $state['bytes'] = $size;

            $interrupted = $status === 0 || ($status >= 500 && $status <= 599);
            $partial = $interrupted && $response['bytes'] > 0;
            $replacement = $offset > 0 && $start === 0 && ($status === 200 || $partial);
            $resumed = $status === 206 || ($partial && !$replacement);
            $wrongStart = $start !== $offset && ($status === 206 || ($resumed && $start >= 0));
            $wrongTotal = $resumed && $total > 0 && $state['total'] > 0 && $total !== $state['total'];
            if ($response['aborted'] || $status === 416 || $this->tooLarge($size, $total)
                || $wrongStart || $wrongTotal
                || ($status === 200 && $start !== 0)) {
                $this->badDownload($state);
                return;
            }
            if ((!$partial && !in_array($status, [200, 206], true)) || $response['bytes'] === 0) {
                $this->fail($state, t('The country database download was interrupted. Retry the install.'));
                return;
            }

            if ($status === 200 || $replacement || $state['total'] === 0) {
                $state['total'] = $total;
            }
            if ($this->tooLarge($size, $state['total'])) {
                $this->badDownload($state);
                return;
            }
            if ($replacement) {
                // Recheck the validators before resuming or recording a replacement response.
                $state['restart_head'] = true;
                $state['step'] = 'preflight';
            } elseif (!$partial && (($state['total'] > 0 && $size === $state['total'])
                || ($status === 200 && $state['total'] === 0 && !$response['timeout']))) {
                $state['step'] = 'decompress';
            }

            $this->save($state);
            if ($state['step'] !== 'download' || $response['timeout'] || $partial) {
                return;
            }
        }
    }

    private function decompress(array $state): void
    {
        $paths = $this->footfallGeoPaths;
        $part = $paths->part();
        $candidate = $paths->candidate();
        $ok = Sources::gzip($state['source'])
            ? $this->expandGzip($part, $candidate)
            : $this->hasFile($part) && $this->partSize() <= Limits::GEO_OUTPUT_MAX && $this->copyToNewFile($part, $candidate);
        if (!$ok) {
            $this->fail($state, t('Could not unpack the country database. Check available disk space and retry.'));
            return;
        }

        $state['step'] = 'verify';
        $this->save($state);
    }

    private function copyToNewFile(string $source, string $destination): bool
    {
        $input = Paths::openTrustedFile($source);
        if ($input === false) {
            return false;
        }
        $output = Paths::openNewFile($destination);
        try {
            if ($output === false) {
                return false;
            }
            $size = @fstat($input)['size'] ?? -1;
            return $size >= 0 && @stream_copy_to_stream($input, $output) === $size && @fflush($output);
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    private function expandGzip(string $part, string $candidate): bool
    {
        $input = Paths::openTrustedFile($part);
        if ($input === false) {
            return false;
        }
        $output = false;
        try {
            if ((fstat($input)['size'] ?? 0) < 18 || fread($input, 2) !== "\x1f\x8b"
                || fseek($input, -8, SEEK_END) !== 0) {
                return false;
            }
            $trailer = fread($input, 8);
            // Decode from the checked handle so a second path open cannot change the input.
            if ($trailer === false || strlen($trailer) !== 8 || !rewind($input)
                || @stream_filter_append($input, 'zlib.inflate', STREAM_FILTER_READ, ['window' => 31]) === false) {
                return false;
            }
            $output = Paths::openNewFile($candidate);
            if ($output === false) {
                return false;
            }
            $bytes = 0;
            $crc = hash_init('crc32b');
            while (!feof($input)) {
                $chunk = @fread($input, 65536);
                if ($chunk === false || ($chunk === '' && !feof($input))) {
                    return false;
                }
                $size = strlen($chunk);
                $bytes += $size;
                if ($bytes > Limits::GEO_OUTPUT_MAX || @fwrite($output, $chunk) !== $size) {
                    return false;
                }
                hash_update($crc, $chunk);
            }

            // Reaching EOF alone does not prove the gzip stream was complete.
            return $trailer === strrev(hash_final($crc, true)).pack('V', $bytes) && @fflush($output);
        } finally {
            fclose($input);
            if (is_resource($output)) {
                fclose($output);
            }
        }
    }

    private function verify(array $state, int $deadline): void
    {
        $paths = $this->footfallGeoPaths;
        $candidate = $paths->candidate();
        try {
            $reader = $this->openDatabase($candidate);
            $metadata = $reader->metadata();
            $liveEpoch = $this->hasFile($paths->live()) ? $this->liveBuildEpoch() : 0;
            if (stripos($metadata['database_type'], 'Country') === false
                || $metadata['build_epoch'] < $liveEpoch
                || $metadata['build_epoch'] > $this->now() + 86400
                || !preg_match('/\A[A-Z]{2}\z/', $reader->country('8.8.8.8'))
                || !preg_match('/\A[A-Z]{2}\z/', $reader->country('1.1.1.1'))) {
                throw new RuntimeException('Country database validation failed');
            }
        } catch (RuntimeException) {
            $this->fail($state, t('The downloaded file is not a valid, current country database.'));
            return;
        }

        $hash = $this->fileHash($candidate);
        $checksumUrl = Sources::checksumUrl($state['source']);
        $budget = $deadline - $this->now();
        if ($checksumUrl !== '' && $budget < Limits::GEO_MIN_BUDGET) {
            return;
        }
        if ($hash === false || ($checksumUrl !== '' && !$this->matchesChecksum($checksumUrl, $hash, min(Limits::GEO_HEAD_SECONDS, $budget)))) {
            $this->fail($state, t('Could not verify the country database checksum. Retry the download.'));
            return;
        }

        $this->save(array_replace($state, [
            'step' => 'activate', 'sha256' => $hash, 'activating' => false,
            'candidate_build_epoch' => $metadata['build_epoch'], 'candidate_database_type' => $metadata['database_type'],
        ]));
    }

    private function liveBuildEpoch(): int
    {
        try {
            return $this->openDatabase($this->footfallGeoPaths->live())->metadata()['build_epoch'];
        } catch (RuntimeException) {
            return 0;
        }
    }

    private function matchesChecksum(string $url, string $hash, int $seconds): bool
    {
        $limit = 1024;
        $response = $this->footfallFetcher->get($url, $seconds, $limit);
        return $response['status'] === 200 && strlen($response['body']) <= $limit
            && preg_match('/\A([0-9a-f]{64})(?![0-9a-f])/i', $response['body'], $matches)
            && hash_equals($hash, strtolower($matches[1]));
    }

    private function activate(array $state): void
    {
        if ($this->recoverActivation($state)) {
            return;
        }

        $paths = $this->footfallGeoPaths;
        $candidate = $paths->candidate();
        if ($state['activating']) {
            if (!$this->restorePrevious()) {
                $this->fail($state, t('Could not restore the previous country database. Check folder permissions and retry.'));
                return;
            }
            $state['activating'] = false;
            if ($this->hasFile($candidate)) {
                $state['step'] = 'verify';
                $this->save($state);
                return;
            }
        }
        if (!$this->hasFile($candidate)) {
            $this->fail($state, t('The verified country database is missing. Retry the install.'));
            return;
        }
        if (!$this->matchesFile($candidate, $state['sha256'])) {
            $state['step'] = 'verify';
            $this->save($state);
            return;
        }

        $live = $paths->live();
        $previous = $paths->prev();
        $backup = $paths->previousCopy();
        $savedPrevious = $paths->rollbackTemp();
        $hadLive = $this->hasFile($live);
        $hadPrevious = $hadLive && $this->hasFile($previous);
        if ($hadLive) {
            if ($this->hasFile($savedPrevious)) {
                $this->fail($state, t('Could not back up the country database. Check disk space and permissions.'));
                return;
            }
            if (($hadPrevious && !$this->copyToNewFile($previous, $savedPrevious))
                || !$this->copyToNewFile($live, $backup) || !$this->renameFile($backup, $previous)) {
                $this->discard($backup, $savedPrevious);
                $this->fail($state, t('Could not back up the country database. Check disk space and permissions.'));
                return;
            }
        }

        $state['activating'] = true;
        $this->save($state);
        $rename = $this->container['footfallActivateRename'] ?? rename(...);
        if (!$this->renameFile($candidate, $live, $rename)) {
            $state['activating'] = $hadLive && !$this->restorePrevious();
            $this->fail($state, t('Could not activate the country database. Check folder permissions and retry.'));
            return;
        }
        $this->finishActivation($state);
    }

    private function restorePrevious(): bool
    {
        $paths = $this->footfallGeoPaths;
        $savedPrevious = $paths->rollbackTemp();
        if ($this->hasFile($savedPrevious)) {
            return $this->renameFile($savedPrevious, $paths->prev());
        }
        return $this->discard($paths->prev());
    }

    private function recoverActivation(array $state): bool
    {
        if ($state['status'] !== 'running' || $state['step'] !== 'activate') {
            return false;
        }
        $paths = $this->footfallGeoPaths;
        if ((!$state['activating'] && $this->hasFile($paths->candidate()))
            || !$this->matchesFile($paths->live(), $state['sha256'])) {
            return false;
        }

        $this->finishActivation($state);
        return true;
    }

    private function finishActivation(array $state): void
    {
        $paths = $this->footfallGeoPaths;
        if ($state['activating'] && $this->hasFile($paths->prev())) {
            $state['prev_source'] = $state['live_source'] ?: $this->active();
            $state['prev_etag'] = $state['live_etag'];
            $state['prev_modified'] = $state['live_modified'];
        }
        $this->discard($paths->rollbackTemp());
        $now = $this->now();
        $this->footfallLookup->clearReader();
        $this->store('geo_active', $state['source']);
        $this->discard($paths->part(), $paths->candidate());
        $this->save(array_replace($this->resetBackoff($state), [
            'status' => 'installed', 'step' => '', 'message' => '', 'activating' => false,
            'installed_at' => $now, 'checked_at' => $now, 'live_source' => $state['source'],
            'build_epoch' => $state['candidate_build_epoch'] ?? $state['build_epoch'],
            'database_type' => $state['candidate_database_type'] ?? $state['database_type'],
            'candidate_build_epoch' => null, 'candidate_database_type' => null,
            'live_etag' => $state['etag'], 'live_modified' => $state['modified'],
        ]));
    }

    private function badDownload(array $state): void
    {
        $this->discard($this->footfallGeoPaths->part());
        $state['url'] = '';
        $this->fail($state, t('The country database download had an invalid range or size. Retry the install.'));
    }

    private function tooLarge(int $bytes, int $total): bool
    {
        return $total > Limits::GEO_DOWNLOAD_MAX || $bytes > Limits::GEO_DOWNLOAD_MAX || ($total > 0 && $bytes > $total);
    }

    private function fail(array $state, string $message, bool $cleanup = true): void
    {
        $paths = $this->footfallGeoPaths;
        if ($cleanup && in_array($state['step'], ['decompress', 'verify'], true)) {
            $this->discard($paths->part(), $paths->candidate());
            $state['url'] = '';
        }
        $this->save(array_replace($this->recordBackoff($state), [
            'status' => 'failed', 'message' => $message, 'bytes' => $this->partSize(),
        ]));
    }

    private function recordBackoff(array $state): array
    {
        $delays = [3600, 21600, 86400];
        $state['retry_at'] = $this->now() + $delays[min($state['failures'], count($delays) - 1)];
        ++$state['failures'];
        return $state;
    }

    private function resetBackoff(array $state): array
    {
        $state['retry_at'] = 0;
        $state['failures'] = 0;
        return $state;
    }

    private function locked(callable $action, mixed $unavailable = null, bool $ensure = true, bool $recover = true): mixed
    {
        $paths = $this->footfallGeoPaths;
        $path = $paths->lock();
        if (($lock = $paths->openLock($path)) === false) {
            return $unavailable;
        }
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB) || !$paths->lockStillCurrent($lock, $path)) {
                return $unavailable;
            }

            if ($ensure && !$paths->ensure()) {
                return $unavailable;
            }
            if ($recover) {
                $this->recoverActivation($this->read());
            }
            return $action();
        } finally {
            fclose($lock);
        }
    }

    private function read(): array
    {
        $data = json_decode($this->footfallState->get('geo_state'), true);
        return array_replace(self::STORED_STATE + self::PRIVATE_STATE, is_array($data) ? $data : []);
    }

    private function save(array $state): void
    {
        $this->store('geo_state', json_encode($state, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE));
    }

    private function store(string $key, string $value): void
    {
        if (!$this->footfallState->set($key, $value)) {
            throw new RuntimeException('Could not save country database state');
        }
    }

    private function selected(): string
    {
        return $this->footfallState->get('geo_source', 'dbip');
    }

    private function active(): string
    {
        return $this->footfallState->get('geo_active', 'off');
    }

    private function isDatabase(string $source): bool
    {
        return $source === 'dbip' || $source === 'sapics';
    }

    private function now(): int
    {
        return ($this->container['footfallClock'] ?? time(...))();
    }

    private function partSize(): int
    {
        $part = $this->footfallGeoPaths->part();
        return $this->hasFile($part) ? (int) @filesize($part) : 0;
    }

    private function hasFile(string $path): bool
    {
        return !is_link(dirname($path)) && Paths::trustedFile($path);
    }

    private function matchesFile(string $path, string $hash): bool
    {
        return $hash !== '' && $this->fileHash($path) === $hash;
    }

    private function fileHash(string $path): string|false
    {
        $stream = Paths::openTrustedFile($path);
        if ($stream === false) {
            return false;
        }
        try {
            $hash = hash_init('sha256');
            $bytes = @hash_update_stream($hash, $stream);
            return $bytes === (fstat($stream)['size'] ?? -1) ? hash_final($hash) : false;
        } finally {
            fclose($stream);
        }
    }

    private function openDatabase(string $path): MmdbReader
    {
        $stream = Paths::openTrustedFile($path);
        if ($stream === false) {
            throw new RuntimeException('Cannot open a trusted country database file');
        }
        try {
            // MmdbReader opens by path. Retain the checked inode across construction.
            $reader = new MmdbReader($path);
            if (!Paths::fileStillCurrent($stream, $path)) {
                $reader->close();
                throw new RuntimeException('Country database file changed during opening');
            }
            return $reader;
        } finally {
            fclose($stream);
        }
    }

    private function renameFile(string $source, string $destination, ?callable $rename = null): bool
    {
        $stream = Paths::openTrustedFile($source);
        if ($stream === false) {
            return false;
        }
        try {
            $rename ??= rename(...);
            return @$rename($source, $destination);
        } finally {
            fclose($stream);
        }
    }

    private function discard(string ...$files): bool
    {
        foreach ($files as $path) {
            if ($this->hasFile($path) && !@unlink($path)) {
                return false;
            }
        }
        return true;
    }
}
