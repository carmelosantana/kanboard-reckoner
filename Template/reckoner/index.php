<?php

$harbor = $this->helper->reckoner->harbor();
$content = $this->render('Reckoner:reckoner/calculator', [
    'idPrefix' => 'reckoner',
    'csrfToken' => $csrfToken,
    'dock' => false,
    'floating' => $harbor,
]);
?>
<?= $harbor ? $this->kit->stage($content) : $content ?>
