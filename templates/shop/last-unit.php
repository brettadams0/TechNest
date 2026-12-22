<?php
use TechNest\Checkout\LastUnitRace;

$stock = $results === [] ? LastUnitRace::STARTING_STOCK : $results[count($results) - 1]['stock'];
?>
<section class="last-unit" aria-labelledby="last-unit-title" data-last-unit>
    <h1 id="last-unit-title">One left. Two buyers.</h1>
    <p>This demo runs on SQLite.</p>
    <form method="post" action="/last-unit">
        <?= $this->csrfField() ?>
        <div class="last-unit__stage" data-ba-stage>
            <div class="last-unit__label">
                <img src="/assets/img/products/logitech-mx-master-3s.svg" alt="" width="160" height="160">
                <div>
                    <span class="last-unit__count" data-stock><?= $stock ?></span>
                    <span><?= $this->e(LastUnitRace::PRODUCT) ?></span>
                </div>
            </div>
            <?php foreach (['a', 'b'] as $buyer): ?>
                <div class="last-unit__buyer last-unit__buyer--<?= $buyer ?>">
                    <h2>Buyer <?= strtoupper($buyer) ?></h2>
                    <button class="button button--ghost" type="button" data-buy="<?= $buyer ?>" aria-label="Buy as buyer <?= strtoupper($buyer) ?>" hidden>Buy</button>
                </div>
            <?php endforeach ?>
        </div>
        <div class="last-unit__actions">
            <button class="button button--primary" name="mode" value="both" data-buy="both">Buy both at once</button>
            <button class="button button--ghost" type="button" data-restock hidden>Restock</button>
        </div>
        <noscript><p>Without JavaScript the two run one after another.</p></noscript>
    </form>
    <p class="last-unit__status" role="status"></p>
    <table class="last-unit__ledger">
        <caption>Stock ledger</caption>
        <thead><tr><th scope="col">Buyer</th><th scope="col">Statement result</th><th scope="col">Stock left</th></tr></thead>
        <tbody>
        <?php foreach (['a', 'b'] as $index => $buyer): ?>
            <tr data-result="<?= $buyer ?>">
                <th scope="row"><?= strtoupper($buyer) ?></th>
                <td><?= $this->e($results[$index]['message'] ?? 'Waiting to buy') ?></td>
                <td><?= $this->e($results[$index]['stock'] ?? '—') ?></td>
            </tr>
        <?php endforeach ?>
        </tbody>
    </table>
</section>
