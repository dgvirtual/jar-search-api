<?php

namespace App\Controllers;

use App\Models\SubscriptionModel;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;

/**
 * Subscription management page.
 *
 * The page is reached either from the session (after a confirmation link was
 * opened) or through the magic link mailed to the address.
 */
class Manage extends BaseController
{
    public function index(): ResponseInterface|RedirectResponse|string
    {
        $subscriptions = service('subscriptions');
        $model         = new SubscriptionModel();
        $model->ensureSchema();

        $sessionEmail = $subscriptions->sessionEmail();
        $email        = $sessionEmail ?? $this->emailFromRequest();

        if ($email === null || $email === '') {
            return redirect()->to(base_url('/'));
        }

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return $this->response->setStatusCode(ResponseInterface::HTTP_BAD_REQUEST)
                ->setBody('Neteisingas el. pašto adresas.');
        }

        $summary = $subscriptions->verifiedSummary($email);
        $key     = $this->request->getGet('key');

        $hasValidKey = $key !== null && $summary['manageKey'] !== '' && hash_equals($summary['manageKey'], (string) $key);

        if (! $hasValidKey && $email !== $sessionEmail) {
            return $this->sendManageLink($email, $summary);
        }

        $subscriptions->remember($email);

        if ($this->request->getMethod() === 'POST') {
            return $this->save($email, $subscriptions->isUnlimited($email));
        }

        return view('manage/index', [
            'email'          => $email,
            'subscriptions'  => $model->forEmail($email),
            'unlimited'      => $subscriptions->isUnlimited($email),
            'subscriptionLimit' => config('Jar')->subscriptionLimit,
        ]);
    }

    /**
     * E-mail address the page was opened for.
     */
    private function emailFromRequest(): ?string
    {
        $email = $this->request->getMethod() === 'POST'
            ? $this->request->getPost('email')
            : $this->request->getGet('email');

        return $email === null ? null : trim((string) $email);
    }

    /**
     * Saves the checkbox selection: checked subscriptions stay, the rest is
     * deleted.
     */
    private function save(string $email, bool $unlimited): RedirectResponse
    {
        $selected = (array) ($this->request->getPost('subscriptions') ?? []);
        $keepIds  = array_map('intval', array_keys($selected));

        $limit = (int) config('Jar')->subscriptionLimit;
        if (! $unlimited && count($keepIds) > $limit) {
            return redirect()->to(site_url('manage.php') . '?toast=limit_exceeded');
        }

        (new SubscriptionModel())->replaceForEmail($email, $keepIds);

        return redirect()->to(site_url('manage.php') . '?toast=success');
    }

    /**
     * Mails the management link to the address.
     *
     * The page itself stays deliberately vague about whether the address has
     * subscriptions; that is only ever revealed inside the mailbox.
     *
     * @param array{count: int, maxedOut: bool, manageKey: string} $summary
     */
    private function sendManageLink(string $email, array $summary): string
    {
        $askedByForm = $this->request->getMethod() === 'POST' && $this->request->getGet('key') === null;
        $startString = $askedByForm
            ? 'Pateikėte prašymą dėl tvarkymo nuorodos gavimo. '
            : 'Prenumeratų neturite, arba verifikavimo kodas nebegalioja. ';

        if ($summary['count'] === 0) {
            $subject = 'Prenumeratų tvarkymo užklausa';
            $message = 'Svetainėje „Juridinių asmenų paieška“ buvo paprašyta šio el. pašto adreso prenumeratų tvarkymo nuorodos.<br><br>'
                . 'Deja, šiuo adresu patvirtintų prenumeratų nėra, todėl nuorodos pateikti negalime. '
                . 'Jei norite gauti pranešimus, grįžkite į paieškos puslapį ir paspauskite varpelio ženklą ties norimu juridiniu asmeniu arba pasirinkite teisinę formą.<br><br>'
                . 'Jei šio prašymo neteikėte, laišką galite ignoruoti.';
        } else {
            $subject = 'Tvarkykite savo prenumeratas';
            $message = 'Prenumeratas galite tvarkyti pasinaudoję šia nuoroda (nuoroda galios iki pirmo prenumeratų pakeitimo):<br>'
                . '<a href="' . esc(service('subscriptions')->manageUrl($email, $summary['manageKey'])) . '">Tvarkyti prenumeratas</a>';
        }

        if (service('jarMailer')->to($email, $subject, $message)) {
            return view('manage/message', [
                'alertClass' => 'alert-info',
                'heading'    => 'Prenumeratų tvarkymo nuorodos',
                'text'       => $startString . '<br> Jei prenumeratų turite, el. laiške, išsiųstame adresu '
                    . esc($email) . ', rasite nuorodą, kurią paspaudę galėsite tvarkyti prenumeratas.',
            ]);
        }

        return view('manage/message', [
            'alertClass' => 'alert-danger',
            'heading'    => 'Prenumeratų tvarkymo nuorodos',
            'text'       => 'El. laiško išsiųsti nepavyko. Bandykite dar kartą arba susisiekite su administratoriumi.',
        ]);
    }
}
