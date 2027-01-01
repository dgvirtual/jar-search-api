<?= $this->extend('layouts/default') ?>

<?= $this->section('content') ?>

<div class="my-3" style="max-width: 900px;">
    <h1 class="display-5">Tvarkyti prenumeratas</h1>

    <?php if (! $unlimited): ?>
        <p>Galite susikurti iki <?= (int) $subscriptionLimit ?> prenumeratų.</p>
    <?php endif; ?>

    <form method="post" action="<?= site_url('manage.php') ?>">
        <div class="table-responsive">
            <table class="table table-bordered">
                <thead>
                    <tr>
                        <th>Tipas</th>
                        <th>Kodas</th>
                        <th>Pavadinimas</th>
                        <th>Prenumeruota</th>
                        <th>Patvirtinta</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($subscriptions as $subscription): ?>
                        <?php
                        $isForm    = $subscription['subscription_type'] === 'form';
                        $code      = $isForm ? $subscription['form_kodas'] : $subscription['ja_kodas'];
                        $name      = $isForm ? $subscription['form_name'] : $subscription['person_name'];
                        $checked   = $subscription['verified'] ? ' checked' : '';
                        ?>
                        <tr>
                            <td><?= $isForm ? 'Teisinė forma' : 'Juridinis asmuo' ?></td>
                            <td><?= esc((string) $code) ?></td>
                            <td><?= esc((string) $name) ?></td>
                            <td><?= esc(substr((string) $subscription['created_at'], 0, 10)) ?></td>
                            <td>
                                <input class="form-check-input" type="checkbox"
                                    name="subscriptions[<?= esc((string) $subscription['id'], 'attr') ?>]"<?= $checked ?>>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <p class="alert alert-info">Išsaugojus formą nepažymėtos prenumeratos bus ištrintos iš Jūsų sąrašo.</p>

        <div class="btn-group">
            <button type="submit" class="btn btn-primary">Išsaugoti</button>
            <a href="<?= base_url('/') ?>" class="btn btn-secondary">Grįžti į svetainę</a>
        </div>
    </form>
</div>

<div class="position-fixed bottom-0 end-0 p-3" style="z-index: 11">
    <div id="toast" class="toast align-items-center border-0" role="alert" aria-live="assertive" aria-atomic="true">
        <div class="d-flex">
            <div class="toast-body" id="toastMessage"></div>
            <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
        </div>
    </div>
</div>

<?= $this->endSection() ?>

<?= $this->section('scripts') ?>
<script>
    document.addEventListener('DOMContentLoaded', function () {
        const messages = {
            success: ['Prenumeratos sėkmingai atnaujintos.', 'text-bg-success'],
            limit_exceeded: ['Viršytas leidžiamų prenumeratų skaičius.', 'text-bg-danger'],
        };
        const toast = messages[new URLSearchParams(window.location.search).get('toast')];

        if (!toast) {
            return;
        }

        const element = document.getElementById('toast');
        document.getElementById('toastMessage').textContent = toast[0];
        element.classList.add(toast[1]);
        new bootstrap.Toast(element).show();
    });
</script>
<?= $this->endSection() ?>
