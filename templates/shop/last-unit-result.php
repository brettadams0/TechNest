<?php
$this->layout('layout', ['title' => 'Last unit']);
?>
<?= $this->insert('shop/last-unit', ['results' => $results]) ?>
