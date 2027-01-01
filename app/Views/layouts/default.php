<!DOCTYPE html>
<html lang="lt">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <link rel="icon" type="image/png" sizes="32x32" href="<?= base_url('favicon.png') ?>">
    <title><?= $this->renderSection('title') ?: 'Juridinių asmenų paieška (patobulinta)' ?></title>
    <meta name="description" content="Juridinių asmenų paieška pagal įvairius kriterijus, sukurta remiantis atvirais Juridinių asmenų registro duomenimis">
    <link rel="canonical" href="<?= base_url('/') ?>">
    <meta name="keywords" content="juridinis asmuo, teisinis statusas, teisinė forma, registracijos data, adresas, kodas, pavadinimas">

    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons/font/bootstrap-icons.css" rel="stylesheet">
    <!-- The application script has to run before Alpine starts, because it
         defines the components Alpine evaluates in the x-data attributes.
         Deferred scripts execute in document order. -->
    <script src="<?= base_url('assets/js/search-app.js') ?>" defer></script>
    <script src="https://cdnjs.cloudflare.com/ajax/libs/alpinejs/3.10.2/cdn.min.js" defer></script>
    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.0/dist/js/bootstrap.bundle.min.js" defer></script>

    <!-- Open Graph tags -->
    <meta property="og:title" content="Juridinių asmenų paieška (patobulinta)">
    <meta property="og:description" content="Juridinių asmenų paieška pagal įvairius kriterijus, sukurta remiantis atvirais Juridinių asmenų registro duomenimis">
    <meta property="og:type" content="website">
    <meta property="og:url" content="<?= base_url('/') ?>">
    <meta property="og:image" content="<?= base_url('favicon.png') ?>">

    <!-- Twitter Card tags -->
    <meta name="twitter:card" content="summary_large_image">
    <meta name="twitter:title" content="Juridinių asmenų paieška (patobulinta)">
    <meta name="twitter:description" content="Juridinių asmenų paieška pagal įvairius kriterijus, sukurta remiantis atvirais Juridinių asmenų registro duomenimis">
    <meta name="twitter:image" content="<?= base_url('favicon.png') ?>">

    <link href="<?= base_url('assets/css/jar.css') ?>" rel="stylesheet">
    <?= $this->renderSection('head') ?>
</head>

<body>
    <?php $containerAttributes = trim($this->renderSection('container_attributes')); ?>
    <div class="container"<?= $containerAttributes === '' ? '' : ' ' . $containerAttributes ?>>

        <nav class="navbar bg-body-tertiary">
            <div class="container">
                <a class="navbar-brand text-uppercase" href="<?= base_url('/') ?>">
                    <img src="<?= base_url('favicon.png') ?>" alt="Logo" width="32" height="32" style="margin-top:-6px"> Juridinių asmenų paieška
                </a>
                <?php if (session()->get('subscription_management_email') !== null): ?>
                    <a class="btn btn-outline-primary btn-sm" href="<?= site_url('manage.php') ?>">Tvarkyti prenumeratas</a>
                <?php endif; ?>
            </div>
        </nav>

        <?= $this->renderSection('content') ?>

        <footer class="bg-light text-center text-lg-start mt-5">
            <div class="row p-3">
                <div class="col text-start">
                    <button type="button" class="btn p-0 m-0 align-baseline border-0" title="SQLite plėtinių būsena"
                        onclick="fetchJarIcuInfo()">&copy;</button>
                    <?php if (date('Y') !== '2024'): ?>
                        2024-<?= date('Y') ?>
                    <?php else: ?>
                        <?= date('Y') ?>
                    <?php endif; ?>
                    Donatas Glodenis, visos teisės saugomos <br><span class="small" id="icuExtensionInUse"></span>
                </div>
                <div class="col text-end">
                    <a href="https://github.com/dgvirtual" class="text-decoration-none text-dark">
                        <i class="bi bi-github"></i> GitHub &nbsp;&nbsp;&nbsp;
                    </a>
                    <a href="https://dg.lapas.info" class="text-decoration-none text-dark">
                        <i class="bi bi-wordpress"></i> Blog
                    </a>
                </div>
            </div>
        </footer>
    </div>

    <?= $this->renderSection('scripts') ?>
</body>

</html>
