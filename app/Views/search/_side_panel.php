<div class="bg-light p-5 rounded">
    <div class="d-none d-lg-block">
        <h1 class="display-4">NAUJA!</h1>
        <p class="lead">Galite <strong>užsiprenumeruoti</strong> pranešimus apie Juridinių asmenų duomenų pakeitimus ir jų viešus pranešimus.</p>
        <hr class="my-4">
        <p>Tai galite padaryti paspaudę <button class="btn btn-sm btn-danger"><i class="bi bi-bell"></i></button> ties juridinio asmens įrašu paieškos rezultatų lentelėje.</p>
        <button type="button" class="btn btn-outline-danger mb-3" data-bs-toggle="modal" data-bs-target="#subscribeFormModal">
            <i class="bi bi-bell"></i> Prenumeruoti visus nurodytos teisinės formos asmenis
        </button>
    </div>
    <h2 class="display-6">Norite tvarkyti prenumeratas?</h2>
    <p>Gaukite nuorodą į jų tvarkymo puslapį įvesdami savo el. pašto adresą:</p>
    <form method="post" action="<?= site_url('manage.php') ?>">
        <div class="input-group mb-3">
            <input type="email" class="form-control" name="email" placeholder="Įveskite savo el. pašto adresą" required>
            <button class="btn btn-primary" type="submit">Gauti nuorodą</button>
        </div>
    </form>
</div>
