<?= $this->extend('layouts/default') ?>

<?= $this->section('content') ?>

<div class="container my-5">
    <div class="alert <?= esc($alertClass, 'attr') ?> mt-5" role="alert">
        <h4 class="alert-heading"><?= esc($heading) ?></h4>
        <p><?= $text ?></p>
        <?= $this->include('partials/window_buttons') ?>
    </div>
</div>

<?= $this->endSection() ?>
