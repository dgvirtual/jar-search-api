<?= $this->extend('layouts/default') ?>

<?= $this->section('container_attributes') ?>x-data="legalPersonApp()"<?= $this->endSection() ?>

<?= $this->section('content') ?>

<p class="mt-3">Norite sužinoti, <em>kiek įmonių įregistruota jūsų name</em>? Ar name, gatvėje, miestelyje <em>yra religinių
        bendruomenių</em>? Ar <em>Jūsų planuojamame įsigyti būste nėra įregistruotų įmonių</em>? Kiek mažųjų bendrijų
    yra jūsų miestelyje? O kiek – Lietuvoje? Visa tai galite sužinoti čia. Ir – Jūsų neerzins <em>Captcha</em> paveikslėliai. </p>
<p><em>Programoje naudojami Juridinių asmenų registro atviri duomenys (<a href="#dataDocs">plačiau</a>).</em></p>

<div class="row">
    <div class="col-12 col-lg-8 col-xl-6 order-2 order-lg-1 my-5">
        <?= $this->include('search/_search_form') ?>
    </div>
    <div class="col-12 col-lg-4 col-xl-6 order-1 order-lg-2 my-5">
        <?= $this->include('search/_side_panel') ?>
    </div>
</div>

<?= $this->include('search/_results') ?>

<div class="row">
    <div class="col col-12 col-lg-6">
        <?= $this->include('partials/api_docs') ?>
    </div>
    <div class="col col-12 col-lg-6">
        <?= $this->include('partials/data_docs') ?>
    </div>
</div>

<?= $this->include('search/_modals') ?>

<div class="position-fixed bottom-0 end-0 p-3" style="z-index: 11">
    <div class="toast align-items-center border-0" :class="toastClass" role="alert"
        aria-live="assertive" aria-atomic="true" x-show="toastVisible" x-ref="toast">
        <div class="d-flex">
            <div class="toast-body" x-text="toastContent"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" @click="hideToast()"
                aria-label="Close"></button>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script type="application/json" id="jar-bootstrap"><?= json_encode([
    'apiUrl'       => site_url('api.php'),
    'subscribeUrl' => site_url('subscribe.php'),
    'baseUrl'      => base_url('/'),
    'forms'        => $forms,
    'statuses'     => $statuses,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
<?= $this->endSection() ?>
