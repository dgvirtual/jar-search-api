<?= $this->extend('layouts/default') ?>

<?= $this->section('content') ?>

<div class="alert <?= esc($alertClass, 'attr') ?> mt-5" role="alert">
    <h4 class="alert-heading"><?= esc($heading) ?></h4>

    <?php foreach ($paragraphs as $paragraph): ?>
        <p><?= $paragraph ?></p>
    <?php endforeach; ?>

    <?php if ($items !== []): ?>
        <hr>
        <ul>
            <?php foreach ($items as $item): ?>
                <li><?= $item ?></li>
            <?php endforeach; ?>
        </ul>
    <?php endif; ?>

    <?= $this->include('partials/window_buttons') ?>
</div>

<?= $this->endSection() ?>
