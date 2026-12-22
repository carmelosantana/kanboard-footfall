<?php
/** The replay player: a standalone, sandboxed document. Only the two nonce scripts run; the events are inert JSON. */
$e = fn (string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="referrer" content="no-referrer">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= t('Session replay') ?></title>
<style>
<?= $css ?>

:root { color-scheme: light dark; --fg: #1d1d1f; --dim: #6e6e73; --line: #d9d9de; --soft: #f2f2f5; --card: #fff; --accent: #2f6fde; --bad: #d1453b; }
@media (prefers-color-scheme: dark) { :root { --fg: #ececf1; --dim: #a1a1aa; --line: #3a3a40; --soft: #26262b; --card: #18181b; --accent: #6ea0ff; --bad: #ff7a6e; } }
* { box-sizing: border-box; }
html, body { height: 100%; margin: 0; }
body { display: flex; flex-direction: column; background: var(--card); color: var(--fg); font: 14px/1.4 system-ui, -apple-system, "Segoe UI", sans-serif; }
#ff-stage { position: relative; flex: 1; min-height: 0; overflow: hidden; background: repeating-linear-gradient(135deg, var(--soft) 0 6px, var(--card) 6px 12px); }
#ff-stage .replayer-wrapper { position: absolute; left: 50%; top: 50%; transform-origin: 0 0; box-shadow: 0 1px 3px rgb(0 0 0 / .18); background: #fff; }
#ff-stage iframe { border: 0; display: block; }
.bar { display: flex; flex-wrap: wrap; align-items: center; gap: 8px 12px; padding: 10px 12px; border-top: 1px solid var(--line); }
button, select { font: inherit; color: inherit; background: var(--soft); border: 1px solid var(--line); border-radius: 6px; padding: 4px 10px; cursor: pointer; }
button:focus-visible, select:focus-visible, input:focus-visible { outline: 2px solid var(--accent); outline-offset: 2px; }
.time { font-variant-numeric: tabular-nums; color: var(--dim); }
.time b { color: var(--fg); font-weight: 600; }
.track { position: relative; flex: 1 1 260px; height: 28px; }
.track input { position: absolute; inset: auto 0 2px; width: 100%; margin: 0; accent-color: var(--accent); }
.track i { position: absolute; top: 2px; width: 7px; height: 7px; margin-left: -3.5px; border-radius: 50%; background: var(--accent); pointer-events: none; }
.track i.rage { border-radius: 0; background: var(--bad); clip-path: polygon(50% 0, 100% 100%, 0 100%); }
label { display: inline-flex; align-items: center; gap: 6px; }
.none { margin: auto; padding: 24px; color: var(--dim); text-align: center; }
</style>
</head>
<body>
<div id="ff-stage" aria-label="<?= $e(t('Recorded page, with all text masked')) ?>"></div>
<div class="bar">
    <button type="button" id="ff-play" aria-pressed="false"><?= t('Play') ?></button>
    <span class="time"><b id="ff-now">0:00</b> / <span id="ff-total">0:00</span></span>
    <div class="track" id="ff-track"><input type="range" id="ff-seek" min="0" max="0" value="0" step="100" aria-label="<?= $e(t('Position')) ?>"></div>
    <label><?= t('Speed') ?> <select id="ff-speed"><option value="1">1×</option><option value="2">2×</option><option value="4">4×</option><option value="8">8×</option></select></label>
    <label><input type="checkbox" id="ff-skip" checked> <?= t('Skip idle time') ?></label>
</div>
<script type="application/json" id="ff-events"><?= $events ?></script>
<script type="application/json" id="ff-text"><?= json_encode(['play' => t('Play'), 'pause' => t('Pause'), 'none' => t('This recording has nothing to play yet.')], JSON_HEX_TAG | JSON_HEX_AMP) ?></script>
<script nonce="<?= $e($nonce) ?>" src="<?= $e($replayer) ?>"></script>
<script nonce="<?= $e($nonce) ?>" src="<?= $e($controls) ?>"></script>
</body>
</html>
