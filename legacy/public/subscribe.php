<?php

// error_reporting(E_ALL);
// ini_set('display_errors', 1);
require_once(__DIR__ . '/../config.php');
require_once(BASE_DIR . 'common/functions.php');
require_once(BASE_DIR . 'back/api-functions.php');
require_once(BASE_DIR . 'common/classes.php');
require_once(BASE_DIR . 'common/notification-functions.php');

// Connect to the database
if (!isset($db)) {
    $db = new mySQLite3(DBFILE);
}
ensureSubscriptionSchema($db);

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['form_count'])) {
    $formCode = filter_var($_GET['form_count'], FILTER_VALIDATE_INT);
    if ($formCode === false || $formCode < 1) {
        respond(400, 'Neteisingas teisinės formos kodas');
    }
    $formQuery = $db->prepare('SELECT 1 FROM forms WHERE form_kodas = :form_kodas');
    if (!$formQuery) {
        throw new RuntimeException('Could not prepare legal form lookup: ' . $db->lastErrorMsg());
    }
    $formQuery->bindValue(':form_kodas', $formCode, SQLITE3_INTEGER);
    $formResult = $formQuery->execute();
    if (!$formResult || !$formResult->fetchArray(SQLITE3_ASSOC)) {
        respond(404, 'Teisinė forma nerasta');
    }
    respond(200, 'Teisinės formos juridinių asmenų skaičius', [
        'active_entities' => getFormSubscriptionEntityCount($db, (int) $formCode),
    ]);
}

$buttonBlock = '<div class="btn-group">
                    <a href="' . BASE_URL . '" class="btn btn-primary">Į svetainę</a>
                    <button onclick="window.close();" class="btn btn-danger">Uždaryti langą</button>
                </div>';

if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['verify']) && (isset($_GET['person']) || isset($_GET['form']))) {
    $ja_kodas = isset($_GET['person']) ? $_GET['person'] : null;
    $form_kodas = isset($_GET['form']) ? $_GET['form'] : null;
    $verification_id = $_GET['verify'];

    // Check if the subscription exists
    if ($ja_kodas !== null) {
        $subscriptionQuery = $db->prepare('SELECT * FROM subscriptions WHERE ja_kodas = :target AND verification_id = :verification_id');
        $subscriptionQuery->bindValue(':target', $ja_kodas, SQLITE3_INTEGER);
    } else {
        $subscriptionQuery = $db->prepare('SELECT * FROM subscriptions WHERE form_kodas = :target AND verification_id = :verification_id');
        $subscriptionQuery->bindValue(':target', $form_kodas, SQLITE3_INTEGER);
    }
    $subscriptionQuery->bindValue(':verification_id', $verification_id, SQLITE3_TEXT);
    $subscriptionResult = $subscriptionQuery->execute();

    $htmlContent = '';
    $subscription = $subscriptionResult->fetchArray(SQLITE3_ASSOC);
    if (!empty($subscription)) {
        $_SESSION['subscription_management_email'] = $subscription['email'];
    }

    // Check if the subscription limit is reached
    $subscriptionData = getVerifiedSubscriptions($db, $subscription['email']);
    if ($subscriptionData['maxedOut']) {
        $htmlContent = '
            <div class="alert alert-warning mt-5" role="alert">
                <h4 class="alert-heading">Prenumeratų limitas pasiektas!</h4>
                <p>Jūs pasiekėte maksimalų patvirtintų prenumeratų skaičių. Prenumeratas galite tvarkyti čia: 
                <a href="' . BASE_URL . 'manage.php?email=' . urlencode($subscription['email']) . '&key=' . $subscriptionData['manageKey'] . '">tvarkyti prenumeratas</a></p>
            </div>';
    } elseif (!empty($subscription)) {
        // Update the subscription to verified
        $updateQuery = $db->prepare('UPDATE subscriptions SET verified = 1 WHERE id = :id');
        $updateQuery->bindValue(':id', $subscription['id'], SQLITE3_INTEGER);
        $updateQuery->execute();

        if ($subscription['subscription_type'] === 'form') {
            $formQuery = $db->prepare('SELECT * FROM forms WHERE form_kodas = :form_kodas');
            $formQuery->bindValue(':form_kodas', $subscription['form_kodas'], SQLITE3_INTEGER);
            $form = $formQuery->execute()->fetchArray(SQLITE3_ASSOC);
            $formEntityCount = getFormSubscriptionEntityCount($db, (int) $subscription['form_kodas']);
            $details = '<li><strong>Teisinė forma:</strong> ' . htmlspecialchars($form['form_pav_ilgas'] ?? '') . '</li>'
                . '<li><strong>Šiuo metu aktyvių juridinių asmenų:</strong> ' . $formEntityCount . '</li>';
            $confirmationText = 'Jūs sėkmingai užsiprenumeravote šios teisinės formos juridinių asmenų pranešimus. '
                . 'Formos pranešimai sujungiami į vieną laišką kiekvienam RC žurnalui.';
        } else {
            $personQuery = $db->prepare('SELECT * FROM persons WHERE ja_kodas = :ja_kodas');
            $personQuery->bindValue(':ja_kodas', $ja_kodas, SQLITE3_INTEGER);
            $person = $personQuery->execute()->fetchArray(SQLITE3_ASSOC);
            $details = '
                <li><strong>Kodas:</strong> ' . htmlspecialchars($person['ja_kodas']) . '</li>
                <li><strong>Pavadinimas:</strong> ' . htmlspecialchars($person['ja_pavadinimas']) . '</li>
                <li><strong>Adresas:</strong> ' . htmlspecialchars($person['adresas']) . '</li>
                <li><strong>Registravimo data:</strong> ' . htmlspecialchars($person['ja_reg_data']) . '</li>';
            $confirmationText = 'Jūs sėkmingai užsiprenumeravote pranešimus apie juridinį asmenį.';
        }

        $htmlContent = '
            <div class="alert alert-success mt-5" role="alert">
                <h4 class="alert-heading">Prenumerata patvirtinta!</h4>
                <p>' . $confirmationText . '</p>
                <hr>
                <ul>' . $details . '</ul>'
                 . $buttonBlock .
            '</div>';

    } else {
        // Display error message if subscription is not found or already verified
        $htmlContent = '
            <div class="alert alert-danger mt-5" role="alert">
                <h4 class="alert-heading">Klaida!</h4>
                <p>Nepavyko patvirtinti prenumeratos. Patikrinkite, ar nuoroda yra teisinga.</p>'
                 . $buttonBlock .
            '</div>';
    }

include(BASE_DIR . 'views/header.php');
echo $htmlContent;
include(BASE_DIR . 'views/footer.php');
return;
}

$data = json_decode(file_get_contents('php://input'), true);

// Validate input data
if (!isset($data['email']) || !filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
    respond(400, 'Neteisingi įvesties duomenys');
}

$email = $data['email'];
$subscriptionType = isset($data['form_kodas']) ? 'form' : 'person';

if ($subscriptionType === 'form') {
    $form_kodas = (int) $data['form_kodas'];
    $formQuery = $db->prepare('SELECT * FROM forms WHERE form_kodas = :form_kodas');
    $formQuery->bindValue(':form_kodas', $form_kodas, SQLITE3_INTEGER);
    $result = $formQuery->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$result) {
        respond(404, 'Teisinė forma nerasta');
    }
    $targetName = $result['form_pav_ilgas'];
    $formEntityCount = getFormSubscriptionEntityCount($db, $form_kodas);
    $dublicates = $db->prepare('SELECT * FROM subscriptions WHERE form_kodas = :target AND email = :email AND verified = 1');
    $dublicates->bindValue(':target', $form_kodas, SQLITE3_INTEGER);
} else {
    if (!isset($data['ja_kodas'])) {
        respond(400, 'Neteisingi įvesties duomenys');
    }
    $ja_kodas = (int) $data['ja_kodas'];
    $personQuery = $db->prepare('SELECT * FROM persons WHERE ja_kodas = :ja_kodas');
    $personQuery->bindValue(':ja_kodas', $ja_kodas, SQLITE3_INTEGER);
    $result = $personQuery->execute()->fetchArray(SQLITE3_ASSOC);
    if (!$result) {
        respond(404, 'Juridinis asmuo nerastas');
    }
    $targetName = $result['ja_pavadinimas'];
    $dublicates = $db->prepare('SELECT * FROM subscriptions WHERE ja_kodas = :target AND email = :email AND verified = 1');
    $dublicates->bindValue(':target', $ja_kodas, SQLITE3_INTEGER);
}
$dublicates->bindValue(':email', $email, SQLITE3_TEXT);
$dublicatesResult = $dublicates->execute();

// Load environment variables
$unlimitedEmails = array_map('trim', explode(',', SUBSCRIPTIONS_UNLIMITED));
$subscriptionLimit = (int)SUBSCRIPTION_LIMIT;

// get verified subscription management key and whether subscription limit is reached
$subscriptionData = getVerifiedSubscriptions($db, $email);

// write the email string with subscriptions management link
$manageString = 'Prenummeratas galite tvarkyti čia: <a href="' . BASE_URL . 'manage.php?email=' . urlencode($email) . '&key=' . $subscriptionData['manageKey'] . '">tvarkyti prenumeratas</a>'; 

if ($foundDuplicates = $dublicatesResult->fetchArray(SQLITE3_ASSOC)) {

    $subject = 'Pakartotinis bandymas prenumeruoti';
    $message = 'Svetainėje „Juridinių asmenų paieška“ gautas pakartotinis prašymas prenumeruoti <strong>' . $targetName .  '</strong> informaciją.<br>'
    . 'Jūs jau prenumeruojate šią informaciją, nieko papildomo daryti nereikia.';
} elseif ($subscriptionData['maxedOut']) {
    $subject = 'Išnaudotas prenumeratų limitas';
    $message = 'Svetainėje „Juridinių asmenų paieška“ gautas prašymas prenumeruoti <strong>' . $targetName .  '</strong> informaciją.<br>'
    . 'Tačiau Jūsų prenumeratų limitas (' . SUBSCRIPTION_LIMIT . ') jau išnaudotas. Norėdami sukurti daugiau prenumeratų, prašome rašyti svetainės administratoriui adresu <em><a href="mailto:' . ADMIN_EMAIL . '">' . ADMIN_EMAIL . '</a></em>.';
    $message .= '<br><br>' . $manageString;
} else {
    // Generate a verification ID
    $verification_id = bin2hex(random_bytes(10));

    // Insert the subscription data into the subscriptions table
    if ($subscriptionType === 'form') {
        $subscriptionQuery = $db->prepare('
            INSERT INTO subscriptions (email, form_kodas, subscription_type, verification_id, created_at)
            VALUES (:email, :target, \'form\', :verification_id, :created_at)
        ');
        $subscriptionQuery->bindValue(':target', $form_kodas, SQLITE3_INTEGER);
    } else {
        $subscriptionQuery = $db->prepare('
            INSERT INTO subscriptions (email, ja_kodas, subscription_type, verification_id, created_at)
            VALUES (:email, :target, \'person\', :verification_id, :created_at)
        ');
        $subscriptionQuery->bindValue(':target', $ja_kodas, SQLITE3_INTEGER);
    }
    $subscriptionQuery->bindValue(':email', $email, SQLITE3_TEXT);
    $subscriptionQuery->bindValue(':verification_id', $verification_id, SQLITE3_TEXT);
    $subscriptionQuery->bindValue(':created_at', TIMESTAMP, SQLITE3_TEXT);
    // Send confirmation email
    $subject = 'Patvirtinkite informacijos prenumeratą';
    $message = 'Sveiki,<br><br>';
    $message .= 'Jūsų el. paštas buvo nurodytas svetainėje „Juridinių asmenų paieška“ prenumeruojant <strong>' . $targetName .  '</strong> informaciją.<br>';
    if ($subscriptionType === 'form') {
        $message .= 'Šiuo metu šiai teisinei formai yra ' . $formEntityCount
            . ' aktyvių juridinių asmenų. Šis skaičius gali keistis.<br>';
        $message .= 'Pranešimai apie šią teisinę formą sujungiami į vieną laišką kiekvienam Registrų centro žurnalui. '
            . 'Atskiri juridinio asmens pranešimai ribojami iki ' . SUBSCRIPTION_EMAIL_DAILY_LIMIT
            . ' laiškų per dieną; viršijus ribą jie sujungiami į suvestinę.<br>';
    }
    $message .= 'Galima sudaryti ne daugiau nei  (' . SUBSCRIPTION_LIMIT . ') nemokamų juridinių asmenų informacinių pranešimų prenumeratų. <br>';
    //$message .= 'Prenumeratos teikiamos be tikslumo ar išsamumo garantijų.<br><br>';
    $message .= 'Prašome patvirtinti prenumeratą paspaudžiant šią nuorodą:<br>';
    $verificationTarget = $subscriptionType === 'form'
        ? 'form=' . $form_kodas
        : 'person=' . $ja_kodas;
    $message .= '<strong><a href="' . BASE_URL . 'subscribe.php?' . $verificationTarget . '&verify=' . $verification_id . '">patvirtinti prenumeratą</a></strong>';
    if ($subscriptionData['count'] > 0) {
        $message .= '<br><br>' . $manageString;
    }
    $message .= '<br><br><br>Jei informacijos neprenumeravote, tiesiog ignoruokite šį laišką.<br><br>';
}

if ($foundDuplicates || $subscriptionData['maxedOut'] || $subscriptionQuery->execute()) {

    if (emailSubscriber($email, $subject, $message)) {
        // privatumo tikslais rodom sėkmės pranešimą nepriklausomai nuo to, ar prenumerata jau egzistuoja
        respond(200, 'Prenumerata sukurta. Prašome patikrinti savo el. paštą, kad patvirtintumėte.');
    } else {
        respond(500, 'Nepavyko išsiųsti patvirtinimo el. laiško');
    }
} else {
    respond(500, 'Nepavyko sukurti prenumeratos');
}