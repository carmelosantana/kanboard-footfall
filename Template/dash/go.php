<!DOCTYPE html>
<html lang="<?= $this->app->jsLang() ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width">
<meta http-equiv="refresh" content="0;url=<?= $this->text->e($to) ?>">
<title><?= $this->text->e($domain) ?></title>
</head>
<body>
<p><a href="<?= $this->text->e($to) ?>"><?= t('Go on to %s', $domain) ?></a></p>
</body>
</html>
