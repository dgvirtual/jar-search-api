<?php

require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/functions.php');
require_once(BASE_DIR . 'back/api-functions.php');
require_once(BASE_DIR . 'common/classes.php');

// Connect to the database
if (!isset($db)) {
    $db = new mySQLite3(DBFILE);
}
ensureSubscriptionSchema($db);

$buttonBlock = '<div class="btn-group">
                    <a href="' . BASE_URL . '" class="btn btn-primary">Į svetainę</a>
                    <button onclick="window.close();" class="btn btn-danger">Uždaryti langą</button>
                </div>';

$unlimitedEmails = array_map('trim', explode(',', SUBSCRIPTIONS_UNLIMITED));

// The session is the normal login state. The email form posts its address;
// only magic-link visits use GET parameters.
$email = subscriptionSessionEmail();
$key = isset($_GET['key']) ? $_GET['key'] : null;
$emailFromRequest = $_SERVER['REQUEST_METHOD'] === 'POST'
    ? (isset($_POST['email']) ? trim($_POST['email']) : null)
    : (isset($_GET['email']) ? $_GET['email'] : null);

if (!$email && !$emailFromRequest) {
    header('Location: ' . BASE_URL);
    exit;
}
if (!$email) {
    $email = $emailFromRequest;
}
if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
    http_response_code(400);
    exit('Neteisingas el. pašto adresas.');
}

// Get verified subscriptions and manage key
$subscriptionData = getVerifiedSubscriptions($db, $email);

if (($subscriptionData['manageKey'] !== '' && $subscriptionData['manageKey'] === $key)
    || $email === subscriptionSessionEmail()) {
    $_SESSION['subscription_management_email'] = $email;
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        // Handle form submission
        $subscriptions = isset($_POST['subscriptions']) ? $_POST['subscriptions'] : [];

        // Fetch all subscriptions for the email
        $subscriptionsQuery = $db->prepare('SELECT * FROM subscriptions WHERE email = :email');
        $subscriptionsQuery->bindValue(':email', $email, SQLITE3_TEXT);
        $subscriptionsResult = $subscriptionsQuery->execute();

        $allSubscriptions = [];
        while ($row = $subscriptionsResult->fetchArray(SQLITE3_ASSOC)) {
            $allSubscriptions[] = $row;
        }

        // Check if the selected number of subscriptions exceeds the allowed limit
        $subscriptionLimit = (int)SUBSCRIPTION_LIMIT;
        if (!in_array($email, $unlimitedEmails) && count($subscriptions) > $subscriptionLimit) {
            // Redirect back with a toast message about exceeding the subscription limit
            header('Location: ' . BASE_URL . 'manage.php?toast=limit_exceeded');
            exit;
        }

        // Update subscriptions
        foreach ($allSubscriptions as $subscription) {
            $id = $subscription['id'];
            if (isset($subscriptions[$id])) {
                // Set verified to 1 for selected subscriptions
                $updateQuery = $db->prepare('UPDATE subscriptions SET verified = 1 WHERE id = :id AND email = :email');
                $updateQuery->bindValue(':id', $id, SQLITE3_INTEGER);
                $updateQuery->bindValue(':email', $email, SQLITE3_TEXT);
                $updateQuery->execute();
            } else {
                // Delete unselected subscriptions
                $deleteQuery = $db->prepare('DELETE FROM subscriptions WHERE id = :id AND email = :email');
                $deleteQuery->bindValue(':id', $id, SQLITE3_INTEGER);
                $deleteQuery->bindValue(':email', $email, SQLITE3_TEXT);
                $deleteQuery->execute();
            }
        }

        // Redirect to the form page with a success toast
        header('Location: ' . BASE_URL . 'manage.php?toast=success');
        exit;
    }

    // Fetch all subscriptions for the email
    $subscriptionsQuery = $db->prepare('
        SELECT s.*,
               p.ja_pavadinimas AS person_name,
               f.form_pav_ilgas AS form_name
        FROM subscriptions s
        LEFT JOIN persons p ON s.subscription_type = \'person\' AND s.ja_kodas = p.ja_kodas
        LEFT JOIN forms f ON s.subscription_type = \'form\' AND s.form_kodas = f.form_kodas
        WHERE s.email = :email
    ');
    $subscriptionsQuery->bindValue(':email', $email, SQLITE3_TEXT);
    $subscriptionsResult = $subscriptionsQuery->execute();

    $subscriptions = [];
    while ($row = $subscriptionsResult->fetchArray(SQLITE3_ASSOC)) {
        $subscriptions[] = $row;
    }

    // Display the subscriptions data in a form
    $htmlContent = '
        <div class="my-3" style="max-width: 900px;">
            <h1 class="display-5">Tvarkyti prenumeratas</h1>';

    if (!in_array($email, $unlimitedEmails)) {
        $htmlContent .= '<p>Galite susikurti iki ' . SUBSCRIPTION_LIMIT . ' prenumeratų.</p>';
    }

    $htmlContent .= '
            <form method="post" action="manage.php">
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
                        <tbody>';

        foreach ($subscriptions as $subscription) {
            $checked = $subscription['verified'] ? 'checked' : '';
            $subscriptionType = $subscription['subscription_type'] === 'form' ? 'Teisinė forma' : 'Juridinis asmuo';
            $subscriptionCode = $subscription['subscription_type'] === 'form' ? $subscription['form_kodas'] : $subscription['ja_kodas'];
            $subscriptionName = $subscription['subscription_type'] === 'form' ? $subscription['form_name'] : $subscription['person_name'];
            $htmlContent .= '
                <tr>
                    <td>' . $subscriptionType . '</td>
                    <td>' . htmlspecialchars((string) $subscriptionCode) . '</td>
                    <td>' . htmlspecialchars((string) $subscriptionName) . '</td>
                    <td>' . substr($subscription['created_at'], 0, 10) . '</td>
                    <td><input type="checkbox" name="subscriptions[' . htmlspecialchars($subscription['id']) . ']" ' . $checked . '></td>
                </tr>';
        }

        $htmlContent .= '
                        </tbody>
                    </table>
                </div>
                <p class="alert alert-info">Išsaugojus formą nepažymėtos prenumeratos bus ištrintos iš Jūsų sąrašo.</p>
                <div class="btn-group">
                    <button type="submit" class="btn btn-primary">Išsaugoti</button>
                    <button type="button" class="btn btn-secondary" onclick="window.location.href=\'' . BASE_URL . '\'">Grįžti į svetainę</button>
                </div>
            </form>
        </div>';
} else {
    // No management session and no valid key: mail the address a manage link.
    // The page itself stays deliberately ambiguous - whether the address has
    // subscriptions is only ever revealed inside the mailbox.
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && $key === null) {
        $startString = 'Pateikėte prašymą dėl tvarkymo nuorodos gavimo. ';
    } else {
        $startString = 'Prenumeratų neturite, arba verifikavimo kodas nebegalioja. ';
    }

    if ($subscriptionData['count'] === 0) {
        // Nothing to manage, so there is no key to build a link from - but the
        // address still gets an explanation instead of silence.
        $subject = 'Prenumeratų tvarkymo užklausa';
        $message = 'Svetainėje „Juridinių asmenų paieška“ buvo paprašyta šio el. pašto adreso prenumeratų tvarkymo nuorodos.<br><br>';
        $message .= 'Deja, šiuo adresu patvirtintų prenumeratų nėra, todėl nuorodos pateikti negalime. '
            . 'Jei norite gauti pranešimus, grįžkite į paieškos puslapį ir paspauskite varpelio ženklą ties norimu juridiniu asmeniu arba pasirinkite teisinę formą.<br><br>'
            . 'Jei šio prašymo neteikėte, laišką galite ignoruoti.';
    } else {
        $subject = 'Tvarkykite savo prenumeratas';
        $message = 'Prenumeratas galite tvarkyti pasinaudoję šia nuoroda (nuoroda galios iki pirmo prenumeratų pakeitimo):<br>';
        $message .= '<a href="' . BASE_URL . 'manage.php?email=' . urlencode($email) . '&key=' . $subscriptionData['manageKey'] . '">Tvarkyti prenumeratas</a>';
    }

    if (emailSubscriber($email, $subject, $message)) {
        $displayMessage = '<p> ' . $startString . '<br> Jei prenumeratų turite, el. laiške, išsiųstame adresu ' . htmlspecialchars($email) . ', rasite nuorodą, kurią paspaudę galėsite tvarkyti prenumeratas.</p>';

        $htmlContent = '
        <div class="container my-5">
            <div class="alert alert-info mt-5" role="alert">
                <h4 class="alert-heading">Prenumeratų tvarkymo nuorodos</h4>
                ' . $displayMessage . $buttonBlock . '
            </div>
        </div>';
    } else {
        $htmlContent = '
        <div class="container my-5" style="max-width: 900px;">
            <div class="alert alert-danger mt-5" role="alert">
                <h4 class="alert-heading">Prenumeratų tvarkymo nuorodos</h4>
                <p>El. laiško išsiųsti nepavyko. Bandykite dar kartą arba susisiekite su administratoriumi.</p>
                ' . $buttonBlock . '
            </div>
        </div>';
    }
}

include(BASE_DIR . 'views/header.php');

echo $htmlContent;

echo '<div class="position-fixed bottom-0 end-0 p-3" style="z-index: 11">
        <div id="toast" class="toast align-items-center text-bg-success border-0" role="alert" aria-live="assertive" aria-atomic="true">
            <div class="d-flex">
                <div class="toast-body" id="toastMessage"></div>
                <button type="button" class="btn-close btn-close-white me-2 m-auto" data-bs-dismiss="toast" aria-label="Close"></button>
            </div>
        </div>
    </div>
    <script>
        document.addEventListener("DOMContentLoaded", function() {
            const urlParams = new URLSearchParams(window.location.search);
            const toastElement = document.getElementById("toast");
            const toastMessage = document.getElementById("toastMessage");
            if (urlParams.get("toast") === "success") {
                toastMessage.textContent = "Prenumeratos sėkmingai atnaujintos.";
                toastElement.classList.add("text-bg-success");
                const toast = new bootstrap.Toast(toastElement);
                toast.show();
            } else if (urlParams.get("toast") === "limit_exceeded") {
                toastMessage.textContent = "Viršytas leidžiamų prenumeratų skaičius.";
                toastElement.classList.add("text-bg-danger");
                const toast = new bootstrap.Toast(toastElement);
                toast.show();
            }
        });
    </script>';

include(BASE_DIR . 'views/footer.php');
