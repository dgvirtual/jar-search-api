<!-- Subscribe Modal -->
<div class="modal fade" id="subscribeModal" tabindex="-1" aria-labelledby="subscribeModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="subscribeModalLabel">Prenumeruoti pranešimus</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Žemiau įrašę savo el. pašto adresą galite prenumeruoti šio juridinio asmens viešus pranešimus bei
                    Registro tvarkytojo pranešimus apie šio juridinio asmens duomenų ir informacijos pakeitimus. </p>
                <form id="subscribeForm" @submit.prevent="submitSubscription">
                    <input type="hidden" id="legalPersonCode" x-model="subscription.ja_kodas">
                    <div class="mb-3">
                        <label for="legalPersonName" class="form-label">Juridinio asmens pavadinimas</label>
                        <input type="text" class="form-control" id="legalPersonName"
                            x-model="subscription.ja_pavadinimas" disabled>
                    </div>
                    <div class="mb-3">
                        <label for="subscriberEmail" class="form-label">Jūsų el. pašto adresas</label>
                        <input type="email" class="form-control" id="subscriberEmail" x-model="subscription.email"
                            required>
                    </div>
                    <div class="btn-group float-end">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Atšaukti</button>
                        <button type="submit" class="btn btn-primary">Prenumeruoti</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Subscribe by legal form Modal -->
<div class="modal fade" id="subscribeFormModal" tabindex="-1" aria-labelledby="subscribeFormModalLabel" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="subscribeFormModalLabel">Prenumeruoti pagal teisinę formą</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <form @submit.prevent="submitFormSubscription">
                    <div class="mb-3">
                        <label for="subscriptionForm" class="form-label">Teisinė forma</label>
                        <select id="subscriptionForm" class="form-select" x-model="formSubscription.form_kodas"
                            @change="refreshFormSubscriptionCount" required>
                            <option value="">Pasirinkite teisinę formą</option>
                            <template x-for="form in legalForms" :key="form.form_kodas">
                                <option :value="form.form_kodas" x-text="form.form_pav_ilgas"></option>
                            </template>
                        </select>
                    </div>
                    <p class="text-muted" x-show="formSubscriptionCountLoading">Skaičiuojama...</p>
                    <div class="alert alert-info" x-show="formSubscriptionEntityCount !== null">
                        Šiuo metu šiai formai yra
                        <strong x-text="formSubscriptionEntityCount"></strong> aktyvių juridinių asmenų.
                        Formos pranešimai sujungiami į vieną laišką kiekvienam RC žurnalui.
                    </div>
                    <div class="alert alert-warning" x-show="formSubscriptionCountError" x-text="formSubscriptionCountError"></div>
                    <p class="text-muted">
                        Atskiri juridinio asmens pranešimai ribojami iki
                        <?= (int) config('Jar')->subscriptionEmailDailyLimit ?> laiškų per dieną; viršijus ribą jie sujungiami į suvestinę.
                    </p>
                    <div class="mb-3">
                        <label for="formSubscriberEmail" class="form-label">Jūsų el. pašto adresas</label>
                        <input type="email" class="form-control" id="formSubscriberEmail" x-model="formSubscription.email" required>
                    </div>
                    <div class="btn-group float-end">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Atšaukti</button>
                        <button type="submit" class="btn btn-primary">Prenumeruoti</button>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

<!-- Details Modal -->
<div class="modal fade" id="detailsModal" tabindex="-1" aria-labelledby="detailsModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="detailsModalLabel">Juridinio asmens duomenys</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="text-center my-3" x-show="modalLoading">
                    <div class="spinner-border" role="status">
                        <span class="visually-hidden">Įkeliama...</span>
                    </div>
                </div>
                <template x-if="selectedPerson">
                    <div x-show="!modalLoading">
                        <table class="table table-bordered">
                            <tr>
                                <th>Kodas</th>
                                <td x-text="selectedPerson.ja_kodas"></td>
                            </tr>
                            <tr>
                                <th>Pavadinimas</th>
                                <td x-text="selectedPerson.ja_pavadinimas"></td>
                            </tr>
                            <tr>
                                <th>Adresas</th>
                                <td x-html="addressWithLink(selectedPerson.adresas)"></td>
                            </tr>
                            <tr>
                                <th>Reg. data</th>
                                <td x-text="selectedPerson.ja_reg_data"></td>
                            </tr>
                            <tr>
                                <th>Teisinė forma</th>
                                <td x-text="selectedPerson.form_pav_ilgas"></td>
                            </tr>
                            <tr>
                                <th>Tipas</th>
                                <td x-text="selectedPerson.tipas"></td>
                            </tr>
                            <tr>
                                <th>Teisinis statusas</th>
                                <td x-text="selectedPerson.stat_pavadinimas"></td>
                            </tr>
                            <tr x-show="selectedPerson.isreg_data">
                                <th>Išregistravimo data</th>
                                <td x-text="selectedPerson.isreg_data"></td>
                            </tr>
                            <tr x-show="selectedPerson.stat_kodas != 0 && !selectedPerson.isreg_data">
                                <th>Teisinio statuso įgijimo data:</th>
                                <td x-text="selectedPerson.stat_data_nuo"></td>
                            </tr>
                            <tr>
                                <th>Duomenys ir dokumentai Registre:</th>
                                <td>
                                    <a rel="noreferrer"
                                        :href="'https://www.registrucentras.lt/jar/p/index.php?kod=' + selectedPerson.ja_kodas"
                                        target="_blank">
                                        <i class="bi bi-person"></i> Pagr. duomenys (reikės captcha)
                                    </a> &nbsp;
                                    <a rel="noreferrer"
                                        :href="'https://www.registrucentras.lt/jar/p/dok.php?kod=' + selectedPerson.ja_kodas"
                                        target="_blank">
                                        <i class="bi bi-person-vcard"></i> Dok. sąrašas
                                    </a>
                                </td>
                            </tr>
                        </table>

                        <div x-show="!selectedPerson.pakeitimai_po_formavimo">
                            <div class="alert alert-danger" role="alert">
                                Papildomų patikrinimų atlikti nepavyko.
                            </div>
                        </div>

                        <div x-show="selectedPerson.pakeitimai_po_formavimo && selectedPerson.pakeitimai_po_formavimo.length > 0">
                            <div class="alert alert-warning" role="alert">
                                Yra naujų, po duomenų paėmimo iš Registro sukurtų dokumentų, tad šie duomenys gali būti
                                neaktualūs.
                            </div>
                        </div>

                        <div x-show="selectedPerson.pakeitimai_po_formavimo && selectedPerson.pakeitimai_po_formavimo.length > 0">
                            <p>Pakeitimai po duomenų paėmimo iš Registro</p>
                            <table class="table table-bordered">
                                <thead>
                                    <tr>
                                        <th>Vėliau registruoti dokumentai</th>
                                        <th>Registracijos data</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    <template x-for="change in selectedPerson.pakeitimai_po_formavimo"
                                        :key="change.dok_reg_data">
                                        <tr>
                                            <td x-text="change.naujas_dok"></td>
                                            <td x-text="change.dok_reg_data"></td>
                                        </tr>
                                    </template>
                                </tbody>
                            </table>
                        </div>

                        <p x-html="queries" style="font-size: 0.8em"></p>
                    </div>
                </template>
                <div x-show="!modalLoading && !selectedPerson">
                    <p>Detalių duomenų rasti nepavyko.</p>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- Help Modal -->
<div class="modal fade" id="searchHelpModal" tabindex="-1" aria-labelledby="searchHelpModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="searchHelpModalLabel">Kaip ieškoti?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p>Privalomų laukų nėra, tačiau bent vieno lauko reikšmė turi būti užpildyta. Teksto laukuose turi būti
                    mažiausiai trys simboliai.</p>

                <p>Naudokite šias gaires, kad tinkamai užpildytumėte paieškos laukus:</p>
                <ul>
                    <li><strong>Kodas</strong>: Įveskite juridinio asmens kodą; galite įvesti ir daugiau nei vieną kodą,
                        tokiu atveju kodus atskirkite kableliais. Pvz., <code>123456789, 987654321</code>.</li>
                    <li><strong>Pavadinimas</strong>: Įveskite juridinio asmens pavadinimą arba jo dalį. Pvz.,
                        <code>UAB Pavyzdinė įmonė</code>. Galima įvesti nepilnus žodžius. Bus ieškomi visi žodžiai.
                    </li>
                    <li><strong>Adresas</strong>: Įveskite adresą arba jo dalį. Naudokite kabutes frazėms, pvz.,
                        <code>"Krokodilo 3-oji g." Vilnius</code>. <em>Pastaba:</em> šiame lauke galima naudoti tik
                        pilnus žodžius.
                    </li>
                    <li><strong>Teisinė forma</strong>: Pasirinkite teisinę formą iš sąrašo.</li>
                    <li><strong>Teisinis statusas</strong>: Pasirinkite teisinį statusą iš sąrašo.</li>
                    <li><strong>Registravimo data, nuo</strong>: Įveskite registravimo datą nuo (YYYY-MM-DD formatu).</li>
                    <li><strong>Registravimo data, iki</strong>: Įveskite registravimo datą iki (YYYY-MM-DD formatu).</li>
                    <li><strong>Rodyti ir išregistruotus</strong>: Pažymėkite šį laukelį, jei norite matyti ir
                        išregistruotus juridinius asmenis.</li>
                    <li><strong>Išregistravimo data, nuo</strong>: Įveskite išregistravimo datą nuo (YYYY-MM-DD
                        formatu), jei pažymėjote laukelį "Rodyti ir išregistruotus".</li>
                    <li><strong>Išregistravimo data, iki</strong>: Įveskite išregistravimo datą iki (YYYY-MM-DD
                        formatu), jei pažymėjote laukelį "Rodyti ir išregistruotus".</li>
                </ul>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Uždaryti</button>
            </div>
        </div>
    </div>
</div>
