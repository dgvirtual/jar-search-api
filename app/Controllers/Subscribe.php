<?php

namespace App\Controllers;

use App\Libraries\ApiResponder;
use App\Models\FormModel;
use App\Models\PersonModel;
use App\Models\SubscriptionModel;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Subscription requests and their e-mail confirmation.
 *
 * Two very different things share this endpoint (as they did before):
 *
 *  - the search page posts JSON here to subscribe to a person or a legal form;
 *  - the confirmation link of the e-mail opens this page and shows the result.
 */
class Subscribe extends BaseController
{
    public function index(): ResponseInterface|string
    {
        $model = new SubscriptionModel();
        $model->ensureSchema();

        if ($this->request->getMethod() === 'GET' && $this->request->getGet('form_count') !== null) {
            return $this->formCount();
        }

        if ($this->request->getMethod() === 'GET' && $this->request->getGet('verify') !== null) {
            return $this->verify();
        }

        return $this->createSubscription();
    }

    /**
     * Number of active legal persons of a legal form, shown in the
     * subscribe-by-form dialog.
     */
    private function formCount(): ResponseInterface
    {
        $responder = new ApiResponder($this->response, $this->request->getHeaderLine('If-None-Match'));
        $formCode  = filter_var($this->request->getGet('form_count'), FILTER_VALIDATE_INT);

        if ($formCode === false || $formCode < 1) {
            return $responder->respond(400, 'Neteisingas teisinės formos kodas');
        }

        if ((new FormModel())->find($formCode) === null) {
            return $responder->respond(404, 'Teisinė forma nerasta');
        }

        return $responder->respond(200, 'Teisinės formos juridinių asmenų skaičius', [
            'active_entities' => service('subscriptions')->entityCountForForm((int) $formCode),
        ]);
    }

    /**
     * Handles the confirmation link of the e-mail.
     */
    private function verify(): string
    {
        $subscriptions = service('subscriptions');
        $personCode    = $this->request->getGet('person');
        $formCode      = $this->request->getGet('form');
        $verification  = (string) $this->request->getGet('verify');

        if ($personCode === null && $formCode === null) {
            return $this->verifyFailed();
        }

        $subscription = (new SubscriptionModel())->findByVerificationId(
            $personCode === null ? null : (int) $personCode,
            $formCode === null ? null : (int) $formCode,
            $verification
        );

        if ($subscription === null) {
            return $this->verifyFailed();
        }

        $subscriptions->remember($subscription['email']);
        $summary = $subscriptions->verifiedSummary($subscription['email']);

        if ($summary['maxedOut']) {
            return view('subscribe/verify', [
                'alertClass' => 'alert-warning',
                'heading'    => 'Prenumeratų limitas pasiektas!',
                'paragraphs' => [
                    'Jūs pasiekėte maksimalų patvirtintų prenumeratų skaičių. Prenumeratas galite tvarkyti čia: '
                    . '<a href="' . esc($subscriptions->manageUrl($subscription['email'], $summary['manageKey'])) . '">tvarkyti prenumeratas</a>',
                ],
                'items'      => [],
            ]);
        }

        (new SubscriptionModel())->confirm((int) $subscription['id']);

        return $subscription['subscription_type'] === 'form'
            ? $this->verifiedForm($subscription)
            : $this->verifiedPerson($subscription, $personCode);
    }

    /**
     * Confirmation page of a legal form subscription.
     *
     * @param array<string, mixed> $subscription
     */
    private function verifiedForm(array $subscription): string
    {
        $formCode = (int) $subscription['form_kodas'];
        $formName = (new FormModel())->fullName($formCode) ?? '';

        return view('subscribe/verify', [
            'alertClass' => 'alert-success',
            'heading'    => 'Prenumerata patvirtinta!',
            'paragraphs' => [
                'Jūs sėkmingai užsiprenumeravote šios teisinės formos juridinių asmenų pranešimus. '
                . 'Formos pranešimai sujungiami į vieną laišką kiekvienam RC žurnalui.',
            ],
            'items'      => [
                '<strong>Teisinė forma:</strong> ' . esc($formName),
                '<strong>Šiuo metu aktyvių juridinių asmenų:</strong> ' . service('subscriptions')->entityCountForForm($formCode),
            ],
        ]);
    }

    /**
     * Confirmation page of a single person subscription.
     *
     * @param array<string, mixed> $subscription
     */
    private function verifiedPerson(array $subscription, ?string $personCode): string
    {
        $person = (new PersonModel())->find((int) ($personCode ?? $subscription['ja_kodas']));

        return view('subscribe/verify', [
            'alertClass' => 'alert-success',
            'heading'    => 'Prenumerata patvirtinta!',
            'paragraphs' => ['Jūs sėkmingai užsiprenumeravote pranešimus apie juridinį asmenį.'],
            'items'      => [
                '<strong>Kodas:</strong> ' . esc((string) ($person['ja_kodas'] ?? '')),
                '<strong>Pavadinimas:</strong> ' . esc((string) ($person['ja_pavadinimas'] ?? '')),
                '<strong>Adresas:</strong> ' . esc((string) ($person['adresas'] ?? '')),
                '<strong>Registravimo data:</strong> ' . esc((string) ($person['ja_reg_data'] ?? '')),
            ],
        ]);
    }

    private function verifyFailed(): string
    {
        return view('subscribe/verify', [
            'alertClass' => 'alert-danger',
            'heading'    => 'Klaida!',
            'paragraphs' => ['Nepavyko patvirtinti prenumeratos. Patikrinkite, ar nuoroda yra teisinga.'],
            'items'      => [],
        ]);
    }

    /**
     * Creates a pending subscription and mails the confirmation link.
     */
    private function createSubscription(): ResponseInterface
    {
        $responder = new ApiResponder($this->response, $this->request->getHeaderLine('If-None-Match'));
        $payload   = $this->request->getJSON(true) ?? [];

        if (! isset($payload['email']) || ! filter_var($payload['email'], FILTER_VALIDATE_EMAIL)) {
            return $responder->respond(400, 'Neteisingi įvesties duomenys');
        }

        $email      = (string) $payload['email'];
        $isForm     = isset($payload['form_kodas']);
        $personCode = $isForm ? null : (int) ($payload['ja_kodas'] ?? 0);
        $formCode   = $isForm ? (int) $payload['form_kodas'] : null;

        $targetName = $this->targetName($isForm, $formCode, $personCode);
        if ($targetName === null) {
            return $responder->respond(404, $isForm ? 'Teisinė forma nerasta' : 'Juridinis asmuo nerastas');
        }

        $subscriptions = service('subscriptions');
        $model         = new SubscriptionModel();
        $summary       = $subscriptions->verifiedSummary($email);
        $duplicate     = $model->findDuplicate($email, $personCode, $formCode);

        if ($duplicate !== null) {
            $subject = 'Pakartotinis bandymas prenumeruoti';
            $message = 'Svetainėje „Juridinių asmenų paieška“ gautas pakartotinis prašymas prenumeruoti <strong>' . $targetName . '</strong> informaciją.<br>'
                . 'Jūs jau prenumeruojate šią informaciją, nieko papildomo daryti nereikia.';
        } elseif ($summary['maxedOut']) {
            $subject = 'Išnaudotas prenumeratų limitas';
            $message = 'Svetainėje „Juridinių asmenų paieška“ gautas prašymas prenumeruoti <strong>' . $targetName . '</strong> informaciją.<br>'
                . 'Tačiau Jūsų prenumeratų limitas (' . config('Jar')->subscriptionLimit . ') jau išnaudotas. Norėdami sukurti daugiau prenumeratų, prašome rašyti svetainės administratoriui adresu <em><a href="mailto:' . config('Jar')->adminEmail . '">' . config('Jar')->adminEmail . '</a></em>.';
            $message .= '<br><br>' . $this->manageString($email, $summary['manageKey']);
        } else {
            [$subject, $message] = $this->confirmationMessage(
                $email,
                $targetName,
                $isForm,
                $formCode,
                $personCode,
                $summary
            );

            $verificationId = bin2hex(random_bytes(10));

            if (! $model->create($email, $personCode, $formCode, $verificationId)) {
                return $responder->respond(500, 'Nepavyko sukurti prenumeratos');
            }

            // The link the recipient has to open to confirm the subscription.
            $target  = $isForm ? 'form=' . $formCode : 'person=' . $personCode;
            $message = str_replace('{{VERIFY_URL}}', esc(site_url('subscribe.php') . '?' . $target . '&verify=' . $verificationId), $message);
        }

        if (! service('jarMailer')->to($email, $subject, $message)) {
            return $responder->respond(500, 'Nepavyko išsiųsti patvirtinimo el. laiško');
        }

        // For privacy reasons the answer is the same whether the subscription
        // is new, already exists or the limit is reached.
        return $responder->respond(200, 'Prenumerata sukurta. Prašome patikrinti savo el. paštą, kad patvirtintumėte.');
    }

    /**
     * Name of the person or legal form a subscription request points at.
     */
    private function targetName(bool $isForm, ?int $formCode, ?int $personCode): ?string
    {
        if ($isForm) {
            return (new FormModel())->fullName((int) $formCode);
        }

        $person = (new PersonModel())->find((int) $personCode);

        return $person === null ? null : (string) $person['ja_pavadinimas'];
    }

    /**
     * Body of the "please confirm your subscription" e-mail.
     *
     * @param array{count: int, maxedOut: bool, manageKey: string} $summary
     *
     * @return array{0: string, 1: string} subject and message
     */
    private function confirmationMessage(
        string $email,
        string $targetName,
        bool $isForm,
        ?int $formCode,
        ?int $personCode,
        array $summary
    ): array {
        $config  = config('Jar');
        $subject = 'Patvirtinkite informacijos prenumeratą';
        $message = 'Sveiki,<br><br>'
            . 'Jūsų el. paštas buvo nurodytas svetainėje „Juridinių asmenų paieška“ prenumeruojant <strong>' . $targetName . '</strong> informaciją.<br>';

        if ($isForm) {
            $message .= 'Šiuo metu šiai teisinei formai yra '
                . service('subscriptions')->entityCountForForm((int) $formCode) . ' aktyvių juridinių asmenų. Šis skaičius gali keistis.<br>';
            $message .= 'Pranešimai apie šią teisinę formą sujungiami į vieną laišką kiekvienam Registrų centro žurnalui. '
                . 'Atskiri juridinio asmens pranešimai ribojami iki ' . $config->subscriptionEmailDailyLimit
                . ' laiškų per dieną; viršijus ribą jie sujungiami į suvestinę.<br>';
        }

        $message .= 'Galima sudaryti ne daugiau nei  (' . $config->subscriptionLimit . ') nemokamų juridinių asmenų informacinių pranešimų prenumeratų. <br>';
        $message .= 'Prašome patvirtinti prenumeratą paspaudžiant šią nuorodą:<br>';
        $message .= '<strong><a href="{{VERIFY_URL}}">patvirtinti prenumeratą</a></strong>';

        if ($summary['count'] > 0) {
            $message .= '<br><br>' . $this->manageString($email, $summary['manageKey']);
        }

        $message .= '<br><br><br>Jei informacijos neprenumeravote, tiesiog ignoruokite šį laišką.<br><br>';

        return [$subject, $message];
    }

    /**
     * Sentence with the link to the subscription management page.
     */
    private function manageString(string $email, string $manageKey): string
    {
        return 'Prenummeratas galite tvarkyti čia: <a href="'
            . esc(service('subscriptions')->manageUrl($email, $manageKey)) . '">tvarkyti prenumeratas</a>';
    }
}
