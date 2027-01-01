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
<?php
// The URLs of the AJAX endpoints are root relative: the page always talks to
// the host it was served from, even when app.baseURL points somewhere else.
$relativeUrl = static fn (string $path): string => parse_url(site_url($path), PHP_URL_PATH) ?? $path;

// Initial state of the form fields. It is rendered here, not in the JavaScript
// file, so the two cannot drift apart.
$initialState = [
    'legalPersonIds'    => '',
    'legalPersonTitle'  => '',
    'legalPersonAddr'   => '',
    'legalPersonForm'   => '',
    'legalPersonStatus' => '',
    'regFrom'           => '',
    'regTo'             => '',
    'unregFrom'         => '',
    'unregTo'           => '',
    'showLiquidated'    => false,
    'subscription'      => ['ja_kodas' => '', 'ja_pavadinimas' => '', 'email' => ''],
    'formSubscription'  => ['form_kodas' => '', 'email' => ''],
];
?>
<script type="application/json" id="jar-bootstrap"><?= json_encode([
    'apiUrl'       => $relativeUrl('api.php'),
    'subscribeUrl' => $relativeUrl('subscribe.php'),
    'baseUrl'      => base_url('/'),
    'forms'        => $forms,
    'statuses'     => $statuses,
    'state'        => $initialState,
], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?></script>
<script>
    /*
     * Fallback component.
     *
     * If search-app.js cannot be loaded (a wrong app.baseURL is the usual
     * reason), Alpine would evaluate the x-model bindings against an empty
     * scope and write the string "undefined" into every form field. Registering
     * the empty state here keeps the page readable and the fields empty; the
     * real component replaces it as soon as the script runs.
     */
    window.legalPersonApp = window.legalPersonApp || (function () {
        const config = JSON.parse(document.getElementById('jar-bootstrap').textContent);

        return function () {
            return Object.assign(JSON.parse(JSON.stringify(config.state || {})), {
                legalForms: config.forms || [],
                legalStatuses: config.statuses || [],
            });
        };
    })();
</script>
<?= $this->endSection() ?>
