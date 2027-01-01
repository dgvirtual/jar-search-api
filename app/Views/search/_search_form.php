<h1 class="display-4 d-block d-lg-none mb-3">Atlikti paiešką</h1>
<div class="row">
    <div class="col col-12">
        <div class="form-floating mb-3">
            <input id="ids" name="ids" type="text" class="form-control"
                placeholder="Juridinių asmenų kodas (ar kodai, atskirti kableliais)" x-model="legalPersonIds"
                @keyup.enter="resetPageAndFetch">
            <label for="ids">Kodas (arba kodai, atskirti kableliais)</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="form-floating mb-3">
            <input id="title" name="title" type="text" class="form-control" placeholder="Pavadinimas"
                x-model="legalPersonTitle" @keyup.enter="resetPageAndFetch">
            <label for="title">Pavadinimas</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="form-floating mb-3">
            <input id="addr" name="addr" type="text" class="form-control" placeholder="Adresas"
                x-model="legalPersonAddr" @keyup.enter="resetPageAndFetch">
            <label for="addr">Adresas</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="form-floating mb-3">
            <select id="form" name="form" class="form-select" x-model="legalPersonForm">
                <option value=""></option>
                <template x-for="form in legalForms" :key="form.form_kodas">
                    <option :value="form.form_kodas" x-text="form.form_pav_ilgas"></option>
                </template>
            </select>
            <label for="form">Teisinė forma</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="form-floating mb-3">
            <select id="status" name="status" class="form-select" x-model="legalPersonStatus">
                <option value=""></option>
                <template x-for="status in legalStatuses" :key="status.stat_kodas">
                    <option :value="status.stat_kodas" x-text="status.stat_pavadinimas"></option>
                </template>
            </select>
            <label for="status">Teisinis statusas</label>
        </div>
    </div>
    <div class="col col-12 col-sm-6">
        <div class="form-floating mb-3">
            <input id="reg_from" name="reg_from" type="text" class="form-control date-input"
                placeholder="Registravimo data, nuo" x-model="regFrom" @keyup.enter="resetPageAndFetch">
            <label for="reg_from">Registravimo data, nuo</label>
        </div>
    </div>
    <div class="col col-12 col-sm-6">
        <div class="form-floating mb-3">
            <input id="reg_to" name="reg_to" type="text" class="form-control date-input"
                placeholder="Registravimo data, iki" x-model="regTo" @keyup.enter="resetPageAndFetch">
            <label for="reg_to">Registravimo data, iki</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="form-check mb-3">
            <input class="form-check-input" type="checkbox" value="" name="showLiquidated" id="showLiquidated"
                @click="$nextTick(() => clearUnregDates());" x-model="showLiquidated">
            <label class="form-check-label" for="showLiquidated">Rodyti ir išregistruotus</label>
        </div>
    </div>
    <div class="col col-12 col-sm-6" x-show="showLiquidated">
        <div class="form-floating mb-3">
            <input id="unreg_from" name="unreg_from" type="text" class="form-control date-input"
                placeholder="Išregistravimo data, nuo" x-model="unregFrom" @keyup.enter="resetPageAndFetch">
            <label for="unreg_from">Išregistravimo data, nuo</label>
        </div>
    </div>
    <div class="col col-12 col-sm-6" x-show="showLiquidated">
        <div class="form-floating mb-3">
            <input id="unreg_to" name="unreg_to" type="text" class="form-control date-input"
                placeholder="Išregistravimo data, iki" x-model="unregTo" @keyup.enter="resetPageAndFetch">
            <label for="unreg_to">Išregistravimo data, iki</label>
        </div>
    </div>
    <div class="col col-12">
        <div class="mb-3 btn-group">
            <button class="btn btn-primary my-1" type="button" style="width:160px;" @click="resetPageAndFetch">
                <span class="bi bi-binoculars"></span> Ieškoti
            </button>
            <button class="btn btn-danger my-1" type="button" @click="clearForm">
                <span class="bi bi-eraser"></span><span class="d-none d-md-inline"> Išvalyti formą</span>
            </button>
            <button x-show="legalPersons.length > 0" class="btn btn-secondary my-1" type="button"
                @click="shareRequestUrl" title="Kopijuoti paskutinės atliktos paieškos nuorodą">
                <i class="bi bi-clipboard"></i><span class="d-none d-md-inline"> Kopijuoti</span>
            </button>
            <button data-bs-toggle="modal" class="btn btn-success my-1" data-bs-target="#searchHelpModal">
                <span class="bi bi-question-circle"></span><span class="d-none d-md-inline"> Kaip
                    ieškoti?</span>
            </button>
        </div>
    </div>
</div>
