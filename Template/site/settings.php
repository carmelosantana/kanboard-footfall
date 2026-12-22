<?php
/** Site settings: tracking switches, goals, funnels, chart notes, sharing and, for apps, the app key. */
$e = fn ($value): string => $this->text->e((string) $value);
$href = fn (string $action): string => $this->url->href('FootfallSiteController', $action, $route);
$remove = fn (string $action, string $field, int $id): string => '<form method="post" action="'.$href($action).'" class="ff-inline">'
    .$this->form->csrf().'<input type="hidden" name="'.$field.'" value="'.$id.'"><button type="submit" class="ff-btn ff-quiet">'.t('Remove').'</button></form>';
$isApp = ($site['kind'] ?? 'web') === 'app';
$switches = [
    'heatmaps' => [t('Heatmaps'), t('Count clicks per element and how far people scroll. No recording, nothing per person. The tag gains data-heatmaps: copy it again from Setup.')],
    'replay' => [t('Session replay'), t('Record visits from people who agree to it, with text and inputs masked. Managers only can watch.')],
    'titles' => [t('Page titles'), t('Keep each page\'s title next to its path.')],
    'report_weekly' => [t('Weekly email'), t('Send the project managers a short summary every Monday.')],
];
?>
<section class="ff ff-settings" id="footfall">
    <header class="ff-head">
        <div>
            <h2><?= t('Site settings') ?> · <?= $e($site['name']) ?></h2>
            <p class="ff-sub"><?= $this->url->link(t('Back to analytics'), 'FootfallController', 'show', $route) ?></p>
        </div>
    </header>

    <div class="ff-grid ff-g2">
        <article class="ff-card" id="ff-set-tracking">
            <header class="ff-ch"><h3><?= t('Tracking') ?></h3></header>
            <form method="post" action="<?= $href('options') ?>" class="ff-form">
                <?= $this->form->csrf() ?>
                <?php foreach ($switches as $name => [$label, $help]): ?>
                    <label class="ff-switch">
                        <input type="checkbox" name="<?= $name ?>" value="1" id="ff-opt-<?= $name ?>"<?= (int) ($site[$name] ?? 0) === 1 ? ' checked' : '' ?>>
                        <span><b><?= $label ?></b><small><?= $help ?></small></span>
                    </label>
                <?php endforeach ?>
                <label for="ff-opt-sample"><?= t('Replay sample (percent of consenting visits)') ?></label>
                <input type="number" name="replay_sample" id="ff-opt-sample" min="1" max="100" value="<?= (int) ($site['replay_sample'] ?? 100) ?>">
                <label for="ff-opt-exclude"><?= t('Paths or countries to ignore, one per line') ?></label>
                <textarea name="exclude" id="ff-opt-exclude" rows="3" placeholder="<?= $e("/admin/*\nDE") ?>" aria-describedby="ff-opt-exclude-help"><?= $e($site['exclude'] ?? '') ?></textarea>
                <small id="ff-opt-exclude-help"><?= t('A path, a path ending in /* for everything below it, or a two-letter country code such as DE.') ?></small>
                <small><?= t('A path ending in /* ignores everything under it.') ?></small>
                <div class="form-actions"><button type="submit" class="btn btn-blue"><?= t('Save') ?></button></div>
            </form>
        </article>

        <article class="ff-card" id="ff-set-share">
            <header class="ff-ch"><h3><?= t('Sharing and API') ?></h3></header>
            <dl class="ff-dl">
                <dt><?= t('Website ID') ?></dt><dd><code><?= $e($site['uuid'] ?? '') ?></code></dd>
                <dt><?= t('Umami-compatible API') ?></dt><dd><code><?= $e($apiUrl) ?></code></dd>
            </dl>
            <p><small><?= t('Umami clients and dashboards use the website ID. Read access needs a personal API key from your user profile, or this site\'s share token.') ?></small></p>
            <?php if (isset($revealed['share'])): ?>
                <?php $shareUrl = $this->url->href('FootfallShareController', 'show', ['plugin' => 'Footfall', 'token' => $revealed['share']], false, '', true); ?>
                <p role="status" data-slot="callout" data-tone="success"><?= t('Copy the share link now. It will not be shown again.') ?></p>
                <p><a id="footfall-share-link" href="<?= $shareUrl ?>" rel="noreferrer"><?= $shareUrl ?></a></p>
                <p><small><?= t('Umami dashboards can use the token alone, in the x-umami-share-token header:') ?></small> <code id="footfall-share-token"><?= $e($revealed['share']) ?></code></p>
            <?php endif ?>
            <form method="post" action="<?= $href('share') ?>" class="ff-inline">
                <?= $this->form->csrf() ?>
                <?php if (($site['share_hash'] ?? '') !== ''): ?>
                    <p><?= t('A share link is active. Anyone holding it can read this site\'s numbers, without signing in.') ?></p>
                    <input type="hidden" name="on" value="1"><button type="submit" class="ff-btn"><?= t('Replace the link') ?></button>
                <?php else: ?>
                    <p><?= t('No share link. Make one to let someone read this site\'s numbers without a Kanboard account.') ?></p>
                    <input type="hidden" name="on" value="1"><button type="submit" class="ff-btn"><?= t('Make a share link') ?></button>
                <?php endif ?>
            </form>
            <?php if (($site['share_hash'] ?? '') !== ''): ?>
                <form method="post" action="<?= $href('share') ?>" class="ff-inline">
                    <?= $this->form->csrf() ?><input type="hidden" name="on" value="0"><button type="submit" class="ff-btn ff-quiet"><?= t('Turn sharing off') ?></button>
                </form>
            <?php endif ?>
            <?php if ($isApp): ?>
                <h4><?= t('App key') ?></h4>
                <?php if (isset($revealed['app_key'])): ?>
                    <p role="status" data-slot="callout" data-tone="success"><?= t('New key made. Builds with the old key stop counting.') ?></p>
                <?php endif ?>
                <p><code id="footfall-app-key"><?= $e($revealed['app_key'] ?? $site['app_key'] ?? '') ?></code></p>
                <p><small><?= t('Apps send events to %s with this key in the App-Key header. It ships inside the app, so treat it as public.', $apiUrl.'/app') ?></small></p>
                <form method="post" action="<?= $href('appKey') ?>" class="ff-inline">
                    <?= $this->form->csrf() ?><button type="submit" class="ff-btn"><?= t('Make a new key') ?></button>
                </form>
            <?php endif ?>
        </article>

        <article class="ff-card" id="ff-set-goals">
            <header class="ff-ch"><h3><?= t('Goals') ?> <small><?= count($goals) ?>/20</small></h3></header>
            <?php if ($goals === []): ?>
                <p class="ff-muted"><?= t('A goal counts the visits that reach a page or send an event.') ?></p>
            <?php else: ?>
                <table class="ff-t"><tbody>
                <?php foreach ($goals as $goal): ?>
                    <tr><th scope="row"><?= $e($goal['name']) ?></th>
                        <td><?= $goal['kind'] === 'event' ? t('Event') : t('Page') ?> <code><?= $e($goal['pattern']) ?></code></td>
                        <td><?= $remove('goalRemove', 'goal_id', (int) $goal['id']) ?></td></tr>
                <?php endforeach ?>
                </tbody></table>
            <?php endif ?>
            <form method="post" action="<?= $href('goal') ?>" class="ff-form ff-fields">
                <?= $this->form->csrf() ?>
                <label><?= t('Name') ?><input type="text" name="name" maxlength="80" required></label>
                <label><?= t('Kind') ?><select name="kind"><option value="path"><?= t('Page') ?></option><option value="event"><?= t('Event') ?></option></select></label>
                <label><?= t('Page or event') ?><input type="text" name="pattern" required placeholder="/thanks*"></label>
                <button type="submit" class="btn btn-blue"><?= t('Add goal') ?></button>
            </form>
        </article>

        <article class="ff-card" id="ff-set-funnels">
            <header class="ff-ch"><h3><?= t('Funnels') ?> <small><?= count($funnels) ?>/10</small></h3></header>
            <?php if ($funnels === []): ?>
                <p class="ff-muted"><?= t('A funnel follows 2 to 5 pages or events in order, within one visit.') ?></p>
            <?php else: ?>
                <table class="ff-t"><tbody>
                <?php foreach ($funnels as $funnel): ?>
                    <tr><th scope="row"><?= $e($funnel['name']) ?></th>
                        <td class="ff-steps"><?= implode(' → ', array_map(fn (array $step): string => ($step[0] === 'event' ? 'event:' : '').$e($step[1]), $funnel['steps'])) ?></td>
                        <td><?= $remove('funnelRemove', 'funnel_id', $funnel['id']) ?></td></tr>
                <?php endforeach ?>
                </tbody></table>
            <?php endif ?>
            <form method="post" action="<?= $href('funnel') ?>" class="ff-form">
                <?= $this->form->csrf() ?>
                <label for="ff-funnel-name"><?= t('Name') ?></label>
                <input type="text" name="name" id="ff-funnel-name" maxlength="80" required>
                <label for="ff-funnel-steps"><?= t('Steps, one per line') ?></label>
                <textarea name="steps" id="ff-funnel-steps" rows="4" required placeholder="/pricing&#10;/signup&#10;event:signup"></textarea>
                <small><?= t('A page path, or event: and an event name.') ?></small>
                <div class="form-actions"><button type="submit" class="btn btn-blue"><?= t('Add funnel') ?></button></div>
            </form>
        </article>

        <article class="ff-card" id="ff-set-notes">
            <header class="ff-ch"><h3><?= t('Chart notes') ?></h3></header>
            <?php if ($notes === []): ?>
                <p class="ff-muted"><?= t('Mark a launch, a campaign or an outage. Notes show as numbered flags on the daily chart.') ?></p>
            <?php else: ?>
                <table class="ff-t"><tbody>
                <?php foreach (array_reverse($notes) as $note): ?>
                    <tr><th scope="row"><?= $e(substr((string) $note['day'], 0, 4).'-'.substr((string) $note['day'], 4, 2).'-'.substr((string) $note['day'], 6, 2)) ?> · <?= $e($note['text']) ?></th>
                        <td><?= $remove('noteRemove', 'note_id', $note['id']) ?></td></tr>
                <?php endforeach ?>
                </tbody></table>
            <?php endif ?>
            <form method="post" action="<?= $href('note') ?>" class="ff-form ff-fields">
                <?= $this->form->csrf() ?>
                <label><?= t('Day (UTC)') ?><input type="date" name="day" required value="<?= gmdate('Y-m-d') ?>"></label>
                <label class="ff-grow"><?= t('Note') ?><input type="text" name="text" maxlength="190" required></label>
                <button type="submit" class="btn btn-blue"><?= t('Add note') ?></button>
            </form>
        </article>
    </div>
</section>
