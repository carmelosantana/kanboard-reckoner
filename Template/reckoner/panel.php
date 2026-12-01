<?= $this->render('Reckoner:reckoner/calculator', [
    'idPrefix' => 'reckoner-dock',
    'csrfToken' => $csrfToken,
    'dock' => true,
    'floating' => false,
]) ?>
