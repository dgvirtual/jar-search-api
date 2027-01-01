/**
 * Front-end application of the legal persons search page.
 *
 * Bootstrap 5 handles the modals, Alpine.js the reactive parts. The URLs and
 * the legal form/status classifiers are rendered into the page by the server
 * (see app/Views/search/index.php) instead of being fetched on load.
 */

/**
 * Configuration rendered by the server into #jar-bootstrap.
 */
const jarConfig = (() => {
    const source = document.getElementById('jar-bootstrap');

    if (!source) {
        return { apiUrl: 'api.php', subscribeUrl: 'subscribe.php', baseUrl: '/', forms: [], statuses: [] };
    }

    return JSON.parse(source.textContent);
})();

/**
 * Shows the SQLite extension status in the footer (click on the © sign).
 */
function fetchJarIcuInfo() {
    fetch(`${jarConfig.apiUrl}?extra=icu`)
        .then((response) => response.json())
        .then((payload) => {
            const target = document.getElementById('icuExtensionInUse');
            if (target && payload.data && payload.data.icuStatus) {
                target.innerText = payload.data.icuStatus;
            }
        })
        .catch((error) => console.error('Error fetching ICU info:', error));
}

function clearUrlParams() {
    const url = new URL(window.location);
    url.search = '';
    window.history.replaceState({}, document.title, url);
}

/**
 * Switches text inputs to native date pickers while they are focused.
 */
document.addEventListener('DOMContentLoaded', () => {
    document.querySelectorAll('.date-input').forEach((input) => {
        input.addEventListener('focus', function handleFocus() {
            this.type = 'date';
        });

        input.addEventListener('blur', function handleBlur() {
            if (!this.value) {
                this.type = 'text';
            }
        });
    });
});

/**
 * Alpine.js component of the search page.
 */
function legalPersonApp() {
    return {
        subscription: { ja_kodas: '', ja_pavadinimas: '', email: '' },
        formSubscription: { form_kodas: '', email: '' },
        formSubscriptionEntityCount: null,
        formSubscriptionCountLoading: false,
        formSubscriptionCountError: '',

        legalPersonIds: '',
        legalPersonTitle: '',
        legalPersonAddr: '',
        legalPersonForm: '',
        legalPersonStatus: '',
        regFrom: '',
        regTo: '',
        unregFrom: '',
        unregTo: '',
        showLiquidated: false,

        legalPersons: [],
        count: {},
        page: 1,
        limit: 20,
        isLoading: false,
        modalLoading: false,
        selectedPerson: null,
        queries: null,
        cache: new Map(),

        legalForms: jarConfig.forms ?? [],
        legalStatuses: jarConfig.statuses ?? [],

        toastContent: '',
        toastMode: 'warning',
        toastVisible: false,

        get toastClass() {
            return `toast align-items-center text-bg-${this.toastMode} border-0`;
        },

        showToast(message, mode = 'warning') {
            this.toastContent = message;
            this.toastMode = mode;
            this.toastVisible = true;

            const toastElement = this.$refs.toast;
            const toast = bootstrap.Toast.getOrCreateInstance(toastElement);
            toast.show();

            toastElement.addEventListener('hidden.bs.toast', () => {
                this.toastVisible = false;
            });
        },

        hideToast() {
            bootstrap.Toast.getOrCreateInstance(this.$refs.toast).hide();
        },

        fetchICUInfo() {
            fetchJarIcuInfo();
        },

        subscribe(personCode) {
            const person = this.legalPersons.find((item) => item.ja_kodas === personCode);

            if (person) {
                this.subscription.ja_kodas = person.ja_kodas;
                this.subscription.ja_pavadinimas = person.ja_pavadinimas;
                this.subscription.email = '';
            }
        },

        async submitSubscription() {
            await this.postSubscription(this.subscription, 'subscribeModal', 'Nepavyko sukurti prenumeratos.');
        },

        async submitFormSubscription() {
            await this.postSubscription(this.formSubscription, 'subscribeFormModal');
        },

        async postSubscription(payload, modalId, fallbackError = null) {
            try {
                const response = await fetch(jarConfig.subscribeUrl, {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify(payload),
                });
                const result = await response.json();

                if (result.status_code === 200) {
                    this.showToast('Prenumeratos prašymas gautas! Ją dar turite patvirtinti, žr. el.p. dėžutę.', 'success');
                    this.hideModal(modalId);
                } else {
                    this.showToast(result.status_message || fallbackError || 'Nepavyko sukurti prenumeratos.', 'danger');
                }
            } catch (error) {
                console.error('Subscription failed:', error);
                this.showToast('Įvyko klaida.', 'danger');
            }
        },

        async refreshFormSubscriptionCount() {
            this.formSubscriptionEntityCount = null;
            this.formSubscriptionCountError = '';

            if (!this.formSubscription.form_kodas) {
                return;
            }

            this.formSubscriptionCountLoading = true;

            try {
                const response = await fetch(
                    `${jarConfig.subscribeUrl}?form_count=${encodeURIComponent(this.formSubscription.form_kodas)}`
                );
                const result = await response.json();

                if (!response.ok || result.status_code !== 200 || !Number.isInteger(result.data.active_entities)) {
                    throw new Error(result.status_message || 'Nepavyko gauti juridinių asmenų skaičiaus.');
                }

                this.formSubscriptionEntityCount = result.data.active_entities;
            } catch (error) {
                this.formSubscriptionCountError = error.message || 'Nepavyko gauti juridinių asmenų skaičiaus.';
            } finally {
                this.formSubscriptionCountLoading = false;
            }
        },

        hideModal(modalId) {
            const modal = bootstrap.Modal.getInstance(document.getElementById(modalId));

            if (modal) {
                modal.hide();
            }
        },

        clearUnregDates() {
            if (!this.showLiquidated) {
                this.unregFrom = '';
                this.unregTo = '';
            }
        },

        clearForm() {
            this.regFrom = '';
            this.regTo = '';
            this.unregFrom = '';
            this.unregTo = '';
            this.legalPersonIds = '';
            this.legalPersonAddr = '';
            this.legalPersonForm = '';
            this.legalPersonStatus = '';
            this.legalPersonTitle = '';
            this.showLiquidated = false;
        },

        resetPageAndFetch() {
            this.page = 1;
            this.fetchLegalPersons();
        },

        handleLegalPersonsResponse(payload) {
            this.legalPersons = payload.data;
            this.count = payload.count;
        },

        hasEnoughInput() {
            const ids = this.legalPersonIds.split(/[\s,]+/).filter((id) => id.trim() !== '');

            return ids.length > 0
                || this.legalPersonTitle.trim().length >= 3
                || this.legalPersonAddr.trim().length >= 3
                || this.legalPersonForm.trim().length >= 1
                || this.legalPersonStatus.trim().length >= 1
                || this.regFrom.length >= 10
                || this.regTo.length >= 10
                || this.unregFrom.length >= 10
                || this.unregTo.length >= 10;
        },

        fetchLegalPersons() {
            this.legalPersons = [];

            if (!this.hasEnoughInput()) {
                this.showToast(
                    'Neįvesti užklausos parametrai, arba jų per mažai (reikalingi mažiausiai 3 simboliai bent viename teksto laukelyje, formos arba statuso pasirinkimas, arba pilna data viename iš datos laukelių)'
                );

                return;
            }

            const ids = this.legalPersonIds.split(/[\s,]+/).filter((id) => id.trim() !== '');
            const params = new URLSearchParams({
                ids: ids.join(','),
                title: this.legalPersonTitle.trim(),
                addr: this.legalPersonAddr.trim(),
                status: this.legalPersonStatus.trim(),
                form: this.legalPersonForm.trim(),
                reg_from: this.regFrom,
                reg_to: this.regTo,
                unreg_from: this.unregFrom,
                unreg_to: this.unregTo,
                show_l: this.showLiquidated,
                limit: this.limit,
                page: this.page,
            });

            const url = `${jarConfig.apiUrl}?${params.toString()}`;

            if (this.cache.has(url)) {
                this.handleLegalPersonsResponse(this.cache.get(url));
                this.isLoading = false;

                return;
            }

            this.isLoading = true;

            this.timeoutId = setTimeout(() => {
                this.isLoading = false;
                this.showToast('Užklausa trunka per ilgai. Galite bandyti iš naujo.', 'danger');
            }, 13000);

            fetch(url)
                .then((response) => response.json())
                .then((payload) => {
                    clearTimeout(this.timeoutId);
                    this.isLoading = false;

                    if (payload.status_code === 200) {
                        this.cache.set(url, payload);
                        this.handleLegalPersonsResponse(payload);
                    } else {
                        this.legalPersons = [];
                        this.count = {};
                        this.showToast(payload.status_message);
                    }
                })
                .catch((error) => {
                    clearTimeout(this.timeoutId);
                    this.isLoading = false;
                    console.error('Error:', error);
                    this.showToast('Atliekant užklausą įvyko klaida, bandykite iš naujo', 'danger');
                });
        },

        fetchDetails(personCode) {
            this.modalLoading = true;
            this.selectedPerson = null;
            this.queries = null;

            fetch(`${jarConfig.apiUrl}?ids=${personCode}&show_l=${this.showLiquidated}&single=true`)
                .then((response) => response.json())
                .then((payload) => {
                    this.modalLoading = false;

                    if (payload.status_code === 200) {
                        this.selectedPerson = payload.data[0];
                        this.queries = payload.queries ?? null;
                    } else {
                        this.showToast(payload.status_message);
                    }
                })
                .catch((error) => {
                    this.modalLoading = false;
                    console.error('Error:', error);
                    this.showToast('Bandant atsisiųsti detales įvyko klaida, bandykite iš naujo', 'danger');
                });
        },

        changePage(pageNumber) {
            const totalPages = Math.ceil(this.count.total / this.limit);
            this.page = Math.max(1, Math.min(pageNumber, totalPages));
            this.fetchLegalPersons();
        },

        addressWithLink(address) {
            return `${address} <a target="_blank" href="https://www.google.com/maps/place/${encodeURIComponent(address)}"><i class="bi bi-pin-map"></i></a>`;
        },

        init() {
            const urlParams = new URLSearchParams(window.location.search);

            if (!urlParams.toString()) {
                return;
            }

            this.legalPersonIds = urlParams.get('ids') || '';
            this.legalPersonTitle = urlParams.get('title') || '';
            this.legalPersonAddr = urlParams.get('addr') || '';
            this.legalPersonForm = urlParams.get('form') || '';
            this.legalPersonStatus = urlParams.get('status') || '';
            this.regFrom = urlParams.get('reg_from') || '';
            this.regTo = urlParams.get('reg_to') || '';
            this.unregFrom = urlParams.get('unreg_from') || '';
            this.unregTo = urlParams.get('unreg_to') || '';
            this.showLiquidated = urlParams.get('show_l') === 'true';

            clearUrlParams();
            this.fetchLegalPersons();
        },

        shareRequestUrl() {
            const params = new URLSearchParams({
                ids: this.legalPersonIds,
                title: this.legalPersonTitle,
                addr: this.legalPersonAddr,
                form: this.legalPersonForm,
                status: this.legalPersonStatus,
                reg_from: this.regFrom,
                reg_to: this.regTo,
                unreg_from: this.unregFrom,
                unreg_to: this.unregTo,
                show_l: this.showLiquidated ? 'true' : '',
            });

            for (const key of Array.from(params.keys())) {
                if (!params.get(key)) {
                    params.delete(key);
                }
            }

            const shareUrl = `${jarConfig.baseUrl}?${params.toString()}`;

            navigator.clipboard.writeText(shareUrl)
                .then(() => this.showToast('Užklausa su parametrais nukopijuota', 'success'))
                .catch((error) => {
                    this.showToast('Užklausos nukopijuoti nepavyko', 'danger');
                    console.error('Nepavyko nukopijuoti užklausos:', error);
                });
        },
    };
}
