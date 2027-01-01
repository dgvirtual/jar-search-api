<div class="table-responsive">
    <nav x-show="count.total > count.limit && count.returned > 0" aria-label="Page navigation">
        <ul class="pagination justify-content-start">
            <li class="page-item" :class="{ disabled: page === 1 }">
                <a title="pirmas" class="page-link" href="#" @click.prevent="changePage(1)"><i class="bi bi-chevron-bar-left"></i></a>
            </li>
            <li class="page-item" x-show="count.total > (count.limit * 5)" :class="{ disabled: page <= 5 }">
                <a title="5 atgal" class="page-link" href="#" @click.prevent="changePage(page - 5)"><i class="bi bi-chevron-double-left"></i></a>
            </li>
            <li class="page-item" :class="{ disabled: page === 1 }">
                <a title="1 atgal" class="page-link" href="#" @click.prevent="changePage(page - 1)"><i class="bi bi-chevron-left"></i></a>
            </li>
            <li class="page-item current">
                <span title="dabartinis puslapis" class="page-link">
                    psl. <span x-text="page"></span> iš <span x-text="Math.ceil(count.total / count.limit)"></span>
                </span>
            </li>
            <li class="page-item" :class="{ disabled: page === Math.ceil(count.total / count.limit) }">
                <a title="1 į priekį" class="page-link" href="#" @click.prevent="changePage(page + 1)"><i class="bi bi-chevron-right"></i></a>
            </li>
            <li class="page-item" x-show="count.total > (count.limit * 5)"
                :class="{ disabled: page + 5 >= Math.ceil(count.total / count.limit) }">
                <a title="5 į priekį" class="page-link" href="#" @click.prevent="changePage(page + 5)"><i class="bi bi-chevron-double-right"></i></a>
            </li>
            <li class="page-item" :class="{ disabled: page === Math.ceil(count.total / count.limit) }">
                <a title="paskutinis" class="page-link" href="#" @click.prevent="changePage(Math.ceil(count.total / count.limit))"><i class="bi bi-chevron-bar-right"></i></a>
            </li>
        </ul>
    </nav>

    <div class="spinner-overlay" x-show="isLoading">
        <div class="spinner-border" role="status">
            <span class="visually-hidden">Įkeliama...</span>
        </div>
    </div>

    <div style="padding: 5px;" class="alert" :class="count.returned === count.total ? 'alert-success' : 'alert-warning'"
        role="alert" x-show="legalPersons.length > 0">
        Rodomi įrašai: <span x-text="count.page * count.limit - count.limit + 1"></span> - <span
            x-text="count.page * count.limit - count.limit + count.returned"></span> iš <span
            x-text="count.total"></span>
    </div>
    <table x-show="legalPersons.length > 0" class="table table-striped">
        <thead>
            <tr>
                <th>Kodas</th>
                <th>Pavadinimas</th>
                <th>Adresas</th>
                <th style="white-space: nowrap;">Registr. data</th>
                <th>Teisinė forma</th>
                <th>Teisinis statusas</th>
                <th>Veiksmai</th>
            </tr>
        </thead>
        <tbody>
            <template x-for="person in legalPersons" :key="person.ja_kodas">
                <tr>
                    <td x-text="person.ja_kodas"></td>
                    <td x-text="person.ja_pavadinimas"></td>
                    <td x-html="addressWithLink(person.adresas)"></td>
                    <td x-text="person.ja_reg_data"></td>
                    <td x-text="person.form_pavadinimas"></td>
                    <td x-text="person.stat_pavadinimas"></td>
                    <td class="text-end">
                        <div class="btn-group">
                            <a href="#" class="btn btn-outline-success btn-sm" title="Peržiūrėti duomenis"
                                @click.prevent="fetchDetails(person.ja_kodas)"
                                data-bs-toggle="modal" data-bs-target="#detailsModal"><i class="bi bi-search"></i></a>
                            <a href="#" class="btn btn-danger btn-sm" title="Prenumeruoti informacinius pranešimus"
                                @click.prevent="subscribe(person.ja_kodas)" data-bs-toggle="modal"
                                data-bs-target="#subscribeModal"><i class="bi bi-bell"></i></a>
                        </div>
                    </td>
                </tr>
            </template>
        </tbody>
    </table>
</div>
