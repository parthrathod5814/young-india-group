<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

require_once __DIR__ . '/admin/inc/config.php';
$pdo = db();

function homeEscape($value): string
{
    return htmlspecialchars(
        (string) ($value ?? ''),
        ENT_QUOTES | ENT_SUBSTITUTE,
        'UTF-8'
    );
}

function homeJsonResponse(array $data, int $statusCode = 200): void
{
    http_response_code($statusCode);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

function homeTextLength(string $value): int
{
    return function_exists('mb_strlen')
        ? mb_strlen($value, 'UTF-8')
        : strlen($value);
}

function homeActivityCategoryGujarati(string $category): string
{
    return match ($category) {
        'Event' => 'કાર્યક્રમ',
        'Donation & Charity' => 'દાન અને સેવાકાર્ય',
        'Blood Drive' => 'રક્તદાન શિબિર',
        'Medical Camp' => 'આરોગ્ય શિબિર',
        'Education' => 'શિક્ષણ',
        'Environment' => 'પર્યાવરણ',
        'Awareness' => 'જાગૃતિ',
        default => 'સમુદાય સેવા',
    };
}

if (empty($_SESSION['home_inquiry_csrf_token'])) {
    $_SESSION['home_inquiry_csrf_token'] = bin2hex(random_bytes(32));
}

/*
 * AJAX handler for the home-page inquiry form.
 * The form must send form_action=submit_inquiry.
 */
if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && ($_POST['form_action'] ?? '') === 'submit_inquiry'
) {
    $sessionToken = (string) ($_SESSION['home_inquiry_csrf_token'] ?? '');
    $submittedToken = (string) ($_POST['csrf_token'] ?? '');

    if ($sessionToken === '' || !hash_equals($sessionToken, $submittedToken)) {
        homeJsonResponse([
            'ok' => false,
            'message' => 'Your session expired. Reload the page and try again.',
        ], 419);
    }

    $name = trim((string) ($_POST['name'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $type = trim((string) ($_POST['type'] ?? ''));
    $message = trim((string) ($_POST['message'] ?? ''));

    $allowedTypes = [
        'Blood Donor Verification',
        'Urgent Blood Request',
        'Volunteer Registration',
        'Welfare / Scholarship Help',
        'Other',
    ];

    $digits = preg_replace('/\D/', '', $phone);

    if (homeTextLength($name) < 2 || homeTextLength($name) > 100) {
        homeJsonResponse([
            'ok' => false,
            'message' => 'Please enter your name (2–100 characters).',
        ], 422);
    }

    if (
        strlen($phone) > 20
        || preg_match('/^\+?[0-9][0-9\s().-]{5,18}[0-9]$/', $phone) !== 1
        || strlen($digits) < 7
        || strlen($digits) > 15
    ) {
        homeJsonResponse([
            'ok' => false,
            'message' => 'Please enter a valid phone number.',
        ], 422);
    }

    if (!in_array($type, $allowedTypes, true)) {
        homeJsonResponse([
            'ok' => false,
            'message' => 'Please select a valid inquiry type.',
        ], 422);
    }

    if (homeTextLength($message) > 5000) {
        homeJsonResponse([
            'ok' => false,
            'message' => 'The message must be 5000 characters or fewer.',
        ], 422);
    }

    try {
        $stmt = $pdo->prepare(
            "INSERT INTO inquiries
                (name, phone, type, status, message, ip_address)
             VALUES
                (:name, :phone, :type, 'New', :message, :ip_address)"
        );

        $stmt->execute([
            ':name' => $name,
            ':phone' => $phone,
            ':type' => $type,
            ':message' => $message !== '' ? $message : null,
            ':ip_address' => substr(
                (string) ($_SERVER['REMOTE_ADDR'] ?? ''),
                0,
                45
            ),
        ]);

        homeJsonResponse([
            'ok' => true,
            'message' => 'Your inquiry was submitted to the Morbi field coordinator.',
        ]);
    } catch (Throwable $e) {
        error_log('Home inquiry submission failed: ' . $e->getMessage());

        homeJsonResponse([
            'ok' => false,
            'message' => 'Could not submit your inquiry. Please try again.',
        ], 500);
    }
}

/*
 * Always initialize this before the page HTML.
 * If the activity query fails, the template safely displays its empty state.
 */
$featuredActivities = [];

try {
    $stmt = $pdo->query(
        "SELECT
            a.id,
            a.title AS original_title,
            a.category,
            a.area,
            a.activity_date,
            a.featured_image,
            a.description AS original_description,
            t.title AS gujarati_title,
            t.short_description AS gujarati_short_description,
            t.description AS gujarati_description
         FROM activities AS a
         LEFT JOIN activity_translations AS t
            ON t.activity_id = a.id
           AND t.language = 'gu'
         WHERE a.status = 'Published'
         ORDER BY a.created_at DESC, a.id DESC
         LIMIT 3"
    );

    $featuredActivities = $stmt->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $e) {
    error_log('Home featured activities query failed: ' . $e->getMessage());
}

$homeCsrfToken = (string) $_SESSION['home_inquiry_csrf_token'];
?>

<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Young India Group – The Deven Rabari Foundation | Morbi</title>
  <meta name="description" content="Empowering youth, serving Morbi. 24/7 emergency blood support, healthcare aid and rural education.">

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700&family=Noto+Sans+Gujarati:wght@400;600;700&family=Plus+Jakarta+Sans:wght@700;800&display=swap" rel="stylesheet">

  <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.2/css/all.min.css">
  <script>document.documentElement.classList.add("js");</script>
  <link rel="stylesheet" href="assets/css/style.css">

  <style>
    .home-toast {
      position: fixed;
      right: 24px;
      bottom: 24px;
      z-index: 10000;
      max-width: min(440px, calc(100vw - 32px));
      padding: 14px 18px;
      border: 1px solid rgba(255,255,255,.2);
      border-radius: 12px;
      color: #fff;
      background: #35105e;
      box-shadow: 0 12px 36px rgba(30, 12, 49, .24);
      font: 600 14px/1.5 Inter, sans-serif;
      opacity: 0;
      pointer-events: none;
      transform: translateY(12px);
      transition: opacity .2s ease, transform .2s ease;
    }

    .home-toast.is-show {
      opacity: 1;
      transform: translateY(0);
    }

    .home-toast.is-error {
      background: #a51d2d;
    }

    .home-toast.is-success {
      background: #23734a;
    }

    #inquiryForm button:disabled {
      cursor: wait;
      opacity: .7;
    }

    /* Extra pieces for the "Our Journey" section only.
       The section itself uses the same .organization-vision classes as the Vision section. */
    .organization-vision__quote {
      margin: 22px 0;
      padding: 20px 24px;
      border-left: 4px solid var(--orange, #e8590c);
      border-radius: 0 14px 14px 0;
      background: #fbf6fe;
      font-style: italic;
      line-height: 2;
    }

    .organization-vision__quote cite {
      display: block;
      margin-top: 12px;
      font-style: normal;
      font-weight: 700;
      color: var(--purple-900, #2e0a5c);
    }

    .organization-vision__quote cite small {
      display: block;
      font-weight: 500;
      color: var(--muted, #6b6b7b);
    }

    .organization-vision__motto {
      margin-top: 18px;
      font-size: 1.15em;
      font-weight: 700;
      line-height: 1.8;
      color: var(--orange-dark, #b8430a);
    }
  </style>
</head>
<body>

<?php include 'header.php'; ?>

<main>

  <!-- ===== HERO ===== -->
<!-- ===== HERO ===== -->
<section class="hero" id="about">

  <!-- Ambient Soft Gradient Glow Orbs -->
  <div class="hero__orb hero__orb--1" aria-hidden="true"></div>
  <div class="hero__orb hero__orb--2" aria-hidden="true"></div>
  <div class="hero__orb hero__orb--3" aria-hidden="true"></div>

  <!-- Giant Kinetic Background Watermark -->
  <div class="hero__bg-type" aria-hidden="true">
    <span class="hero__bg-word hero__bg-word--bottom">.</span>
    <span class="hero__bg-word hero__bg-word--top">YOUNG INDIA GROUP</span>
  </div>

  <!-- Lightweight 3D Projected Particle Canvas -->
  <canvas id="heroParticles" aria-hidden="true"></canvas>

  <div class="container hero__grid">

    <!-- Left Content -->
    <div class="hero__content">
      <div class="chip">
        <span class="chip__est"><span class="chip__dot"></span>EST. GUJARAT</span>
        <span class="chip__tag">SPEAK • ACT • CHANGE</span>
      </div>

      <h1 class="hero__title">Empowering Youth, Serving Morbi</h1>
      <p lang="gu" class="hero__gujarati">યુવા શક્તિ, સેવા ભક્તિ</p>

      <p class="hero__text">
        Carrying forward the humanitarian mission of Shri Deven Rabari — uniting
        youth power for 24/7 emergency blood support, healthcare aid, and rural
        education across Morbi district.
      </p>

      <div class="hero__actions">
        <a href="bloodhub.php" class="btn btn--orange">
          <i class="fa-solid fa-droplet"></i>
          <span lang="gu">તાત્કાલિક રક્ત સહાય (Urgent Blood)</span>
        </a>
        <a href="volunteers.php" class="btn btn--purple">
          <i class="fa-solid fa-people-group"></i>
          <span lang="gu">સ્વયંસેવક જોડાઓ (Join Volunteer)</span>
        </a>
      </div>

      <ul class="hero__trust">
        <li><i class="fa-solid fa-circle-check"></i>100% Free Public Relief</li>
        <li><i class="fa-solid fa-stopwatch"></i>&lt;15 Mins Match Response</li>
        <li><i class="fa-solid fa-shield-halved"></i>Govt. Regd No. U88900GJ2026NPL181119</li>
      </ul>
    </div>

    <!-- Right 3D Morbi Heritage Gate + Portrait Showcase -->
    <div class="portrait-stage" id="portraitStage">
      <figure class="portrait-card3d auto-sway" id="portraitCard3D">

        <!-- Soft Circular Aura Halo -->
        <div class="portrait-aura" aria-hidden="true"></div>

        <!-- Rotating Geometric Heritage Ring -->
        <div class="portrait-ring" aria-hidden="true">
          <svg viewBox="0 0 500 500" fill="none">
            <circle cx="250" cy="250" r="236" stroke="url(#ringGrad1)" stroke-width="1.4" stroke-dasharray="10 10"/>
            <circle cx="250" cy="250" r="218" stroke="url(#ringGrad2)" stroke-width="1" stroke-dasharray="4 14" class="ring-reverse"/>
            <circle cx="250" cy="14" r="4" fill="#f97316"/>
            <circle cx="486" cy="250" r="3.5" fill="#7c3aed"/>
            <circle cx="250" cy="486" r="4" fill="#fbbf24"/>
            <circle cx="14" cy="250" r="3.5" fill="#a855f7"/>
            <defs>
              <linearGradient id="ringGrad1" x1="0" y1="0" x2="500" y2="500">
                <stop offset="0%" stop-color="#7c3aed" stop-opacity="0.55"/>
                <stop offset="50%" stop-color="#f97316" stop-opacity="0.45"/>
                <stop offset="100%" stop-color="#7c3aed" stop-opacity="0.55"/>
              </linearGradient>
              <linearGradient id="ringGrad2" x1="500" y1="0" x2="0" y2="500">
                <stop offset="0%" stop-color="#fbbf24" stop-opacity="0.5"/>
                <stop offset="100%" stop-color="#9333ea" stop-opacity="0.45"/>
              </linearGradient>
            </defs>
          </svg>
        </div>

        <!-- Warm Sunrise Glow behind Clock Tower -->
        <div class="portrait-sunbeam" aria-hidden="true"></div>


          <!-- DETAILED VECTOR: MORBI CLOCK TOWER GATE (NEHRU GATE) -->
          <div class="portrait__gate" aria-hidden="true">
            <svg viewBox="0 0 540 480" fill="none" xmlns="http://www.w3.org/2000/svg">
              <defs>
                <linearGradient id="stoneLight" x1="0" y1="0" x2="1" y2="1">
                  <stop offset="0%" stop-color="#f9e6cf"/>
                  <stop offset="50%" stop-color="#ecc7a3"/>
                  <stop offset="100%" stop-color="#d29f79"/>
                </linearGradient>
                <linearGradient id="stoneMid" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="#e9c19c"/>
                  <stop offset="60%" stop-color="#d3a078"/>
                  <stop offset="100%" stop-color="#b8815e"/>
                </linearGradient>
                <linearGradient id="stoneDark" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="#b98360"/>
                  <stop offset="100%" stop-color="#8c5a44"/>
                </linearGradient>
                <linearGradient id="domeGrad" x1="0.15" y1="0" x2="0.85" y2="1">
                  <stop offset="0%" stop-color="#fdecd8"/>
                  <stop offset="45%" stop-color="#e4b891"/>
                  <stop offset="85%" stop-color="#be8662"/>
                  <stop offset="100%" stop-color="#9e6b4f"/>
                </linearGradient>
                <linearGradient id="archSky" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="#fff4e6"/>
                  <stop offset="55%" stop-color="#f5e3ff"/>
                  <stop offset="100%" stop-color="#d9c0f7"/>
                </linearGradient>
                <linearGradient id="gateFadeBottom" x1="0" y1="0" x2="0" y2="1">
                  <stop offset="0%" stop-color="white" stop-opacity="1"/>
                  <stop offset="76%" stop-color="white" stop-opacity="0.95"/>
                  <stop offset="100%" stop-color="white" stop-opacity="0"/>
                </linearGradient>
                <mask id="gateSoftMask">
                  <rect x="0" y="0" width="540" height="480" fill="url(#gateFadeBottom)"/>
                </mask>
                <radialGradient id="towerHalo" cx="50%" cy="35%" r="55%">
                  <stop offset="0%" stop-color="#fef3c7" stop-opacity="0.6"/>
                  <stop offset="100%" stop-color="#f5edff" stop-opacity="0"/>
                </radialGradient>
              </defs>

              <circle cx="260" cy="180" r="190" fill="url(#towerHalo)"/>

              <!-- Animated Flying Birds -->
              <g stroke="#7c5678" stroke-width="2" stroke-linecap="round" fill="none" opacity="0.58">
                <path class="bird bird--1" d="M88 128 Q94 121 100 128 Q106 121 112 128"/>
                <path class="bird bird--2" d="M126 112 Q130 107 135 112 Q140 107 144 112"/>
                <path class="bird bird--3" d="M108 148 Q112 143 116 148 Q120 143 124 148"/>
                <path class="bird bird--4" d="M72 152 Q76 147 80 152 Q84 147 88 152"/>
                <path class="bird bird--5" d="M148 136 Q151 132 155 136 Q159 132 162 136"/>
              </g>

              <g mask="url(#gateSoftMask)">
                <!-- Side Fortified Rampart Walls -->
                <g opacity="0.88">
                  <rect x="8" y="346" width="118" height="120" fill="url(#stoneMid)"/>
                  <rect x="8" y="338" width="118" height="10" fill="url(#stoneDark)"/>
                  <g fill="url(#stoneLight)" stroke="#b37f5c" stroke-width="0.6">
                    <rect x="14" y="332" width="10" height="8" rx="1"/>
                    <rect x="30" y="332" width="10" height="8" rx="1"/>
                    <rect x="46" y="332" width="10" height="8" rx="1"/>
                    <rect x="62" y="332" width="10" height="8" rx="1"/>
                    <rect x="78" y="332" width="10" height="8" rx="1"/>
                    <rect x="94" y="332" width="10" height="8" rx="1"/>
                  </g>
                  <path d="M58 455 L58 398 Q74 378 90 398 L90 455 Z" fill="url(#stoneDark)" opacity="0.45"/>
                  <rect x="52" y="388" width="44" height="6" fill="url(#stoneDark)" opacity="0.55"/>

                  <rect x="394" y="346" width="124" height="120" fill="url(#stoneMid)"/>
                  <rect x="394" y="338" width="124" height="10" fill="url(#stoneDark)"/>
                  <g fill="url(#stoneLight)" stroke="#b37f5c" stroke-width="0.6">
                    <rect x="410" y="332" width="10" height="8" rx="1"/>
                    <rect x="426" y="332" width="10" height="8" rx="1"/>
                    <rect x="442" y="332" width="10" height="8" rx="1"/>
                    <rect x="458" y="332" width="10" height="8" rx="1"/>
                    <rect x="474" y="332" width="10" height="8" rx="1"/>
                    <rect x="490" y="332" width="10" height="8" rx="1"/>
                  </g>
                  <path d="M430 455 L430 398 Q446 378 462 398 L462 455 Z" fill="url(#stoneDark)" opacity="0.45"/>
                </g>

                <!-- Central Clock Tower Dome & Finial -->
                <line x1="260" y1="22" x2="260" y2="50" stroke="#9e6b4f" stroke-width="2.2" stroke-linecap="round"/>
                <circle cx="260" cy="36" r="3.4" fill="#d99f6b"/>
                <circle cx="260" cy="44" r="4.8" fill="#c78a5d"/>
                <ellipse cx="260" cy="50" rx="8" ry="3.2" fill="#b37850"/>

                <path d="M222 96 C218 76 232 56 260 50 C288 56 302 76 298 96 Z" fill="url(#domeGrad)" stroke="#a87657" stroke-width="0.8"/>
                <path d="M260 50 C252 68 250 84 250 96" stroke="#b37f5c" stroke-width="0.8" opacity="0.55"/>
                <path d="M260 50 C268 68 270 84 270 96" stroke="#b37f5c" stroke-width="0.8" opacity="0.55"/>
                <path d="M260 50 C238 66 234 82 234 96" stroke="#b37f5c" stroke-width="0.7" opacity="0.45"/>
                <path d="M260 50 C282 66 286 82 286 96" stroke="#b37f5c" stroke-width="0.7" opacity="0.45"/>

                <rect x="217" y="96" width="86" height="14" rx="2" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.8"/>
                <path d="M217 104 H303" stroke="#9e6b4f" stroke-width="0.8" opacity="0.5"/>

                <!-- Top Projecting Chhajja Eaves & Brackets -->
                <polygon points="196,112 324,112 314,122 206,122" fill="url(#stoneDark)"/>
                <rect x="193" y="108" width="134" height="5" rx="1" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.7"/>
                <g fill="#8c5a44" opacity="0.75">
                  <rect x="206" y="122" width="4" height="6"/><rect x="216" y="122" width="4" height="6"/>
                  <rect x="226" y="122" width="4" height="6"/><rect x="236" y="122" width="4" height="6"/>
                  <rect x="246" y="122" width="4" height="6"/><rect x="258" y="122" width="4" height="6"/>
                  <rect x="270" y="122" width="4" height="6"/><rect x="280" y="122" width="4" height="6"/>
                  <rect x="290" y="122" width="4" height="6"/><rect x="300" y="122" width="4" height="6"/>
                  <rect x="310" y="122" width="4" height="6"/>
                </g>

                <!-- Clock Chamber -->
                <rect x="210" y="122" width="100" height="94" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.9"/>
                <rect x="210" y="122" width="10" height="94" fill="url(#stoneMid)" stroke="#a87657" stroke-width="0.6"/>
                <rect x="300" y="122" width="10" height="94" fill="url(#stoneMid)" stroke="#a87657" stroke-width="0.6"/>
                <g stroke="#b37f5c" stroke-width="0.6" opacity="0.35">
                  <line x1="220" y1="138" x2="300" y2="138"/>
                  <line x1="220" y1="154" x2="300" y2="154"/>
                  <line x1="220" y1="184" x2="300" y2="184"/>
                  <line x1="220" y1="200" x2="300" y2="200"/>
                </g>

                <!-- Animated Morbi Clock Face -->
                <circle cx="260" cy="168" r="30" fill="#a87657" opacity="0.45"/>
                <circle cx="260" cy="168" r="27" fill="#fdfaf5" stroke="#8f5f45" stroke-width="2.6"/>
                <circle cx="260" cy="168" r="22.5" fill="none" stroke="#c79570" stroke-width="0.8"/>
                <g stroke="#4a2c22" stroke-width="1.6" stroke-linecap="round">
                  <line x1="260" y1="147" x2="260" y2="152"/><line x1="260" y1="184" x2="260" y2="189"/>
                  <line x1="239" y1="168" x2="244" y2="168"/><line x1="276" y1="168" x2="281" y2="168"/>
                  <line x1="245.5" y1="153.5" x2="248.5" y2="156.5"/><line x1="271.5" y1="156.5" x2="274.5" y2="153.5"/>
                  <line x1="245.5" y1="182.5" x2="248.5" y2="179.5"/><line x1="271.5" y1="179.5" x2="274.5" y2="182.5"/>
                </g>
                <line id="clockHour" x1="260" y1="168" x2="251" y2="157" stroke="#2e1065" stroke-width="2.4" stroke-linecap="round"/>
                <line id="clockMin" x1="260" y1="168" x2="272" y2="154" stroke="#2e1065" stroke-width="1.8" stroke-linecap="round"/>
                <line class="clock-sec" x1="260" y1="168" x2="260" y2="148" stroke="#ea580c" stroke-width="1.1" stroke-linecap="round"/>
                <circle cx="260" cy="168" r="2.6" fill="#2e1065"/>

                <!-- Middle Pedestal & Jali Balcony -->
                <rect x="198" y="214" width="124" height="7" rx="1" fill="url(#stoneDark)"/>
                <rect x="204" y="221" width="112" height="58" fill="url(#stoneMid)" stroke="#a87657" stroke-width="0.8"/>
                <path d="M248 269 L248 242 Q260 228 272 242 L272 269 Z" fill="#9c6a50" opacity="0.72"/>
                <rect x="245" y="267" width="30" height="5" fill="url(#stoneDark)"/>
                <g fill="none" stroke="#f5dfca" stroke-width="1.1" opacity="0.75">
                  <rect x="208" y="246" width="32" height="22"/><rect x="280" y="246" width="32" height="22"/>
                  <line x1="216" y1="246" x2="216" y2="268"/><line x1="224" y1="246" x2="224" y2="268"/><line x1="232" y1="246" x2="232" y2="268"/>
                  <line x1="288" y1="246" x2="288" y2="268"/><line x1="296" y1="246" x2="296" y2="268"/><line x1="304" y1="246" x2="304" y2="268"/>
                </g>

                <!-- Upper Twin Chhatri Pavilions -->
                <g transform="translate(170, 174)">
                  <line x1="0" y1="0" x2="0" y2="16" stroke="#9e6b4f" stroke-width="1.6"/>
                  <circle cx="0" cy="10" r="2.2" fill="#d39666"/>
                  <path d="M-19 36 C-22 24 -12 16 0 14 C12 16 22 24 19 36 Z" fill="url(#domeGrad)" stroke="#a87657" stroke-width="0.7"/>
                  <polygon points="-28,39 28,39 23,46 -23,46" fill="url(#stoneDark)"/>
                  <rect x="-25" y="36" width="50" height="4" fill="url(#stoneLight)"/>
                  <rect x="-18" y="46" width="4" height="34" fill="url(#stoneMid)"/>
                  <rect x="-7" y="46" width="3.5" height="34" fill="url(#stoneLight)"/>
                  <rect x="3.5" y="46" width="3.5" height="34" fill="url(#stoneLight)"/>
                  <rect x="14" y="46" width="4" height="34" fill="url(#stoneMid)"/>
                  <path d="M-14 54 Q-10.5 47 -7 54 M-3.5 54 Q0 46 3.5 54 M7 54 Q10.5 47 14 54" stroke="#9e6b4f" stroke-width="1.4" fill="none"/>
                  <rect x="-26" y="78" width="52" height="16" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.7"/>
                  <rect x="-28" y="92" width="56" height="8" fill="url(#stoneDark)"/>
                </g>

                <g transform="translate(350, 174)">
                  <line x1="0" y1="0" x2="0" y2="16" stroke="#9e6b4f" stroke-width="1.6"/>
                  <circle cx="0" cy="10" r="2.2" fill="#d39666"/>
                  <path d="M-19 36 C-22 24 -12 16 0 14 C12 16 22 24 19 36 Z" fill="url(#domeGrad)" stroke="#a87657" stroke-width="0.7"/>
                  <polygon points="-28,39 28,39 23,46 -23,46" fill="url(#stoneDark)"/>
                  <rect x="-25" y="36" width="50" height="4" fill="url(#stoneLight)"/>
                  <rect x="-18" y="46" width="4" height="34" fill="url(#stoneMid)"/>
                  <rect x="-7" y="46" width="3.5" height="34" fill="url(#stoneLight)"/>
                  <rect x="3.5" y="46" width="3.5" height="34" fill="url(#stoneLight)"/>
                  <rect x="14" y="46" width="4" height="34" fill="url(#stoneMid)"/>
                  <path d="M-14 54 Q-10.5 47 -7 54 M-3.5 54 Q0 46 3.5 54 M7 54 Q10.5 47 14 54" stroke="#9e6b4f" stroke-width="1.4" fill="none"/>
                  <rect x="-26" y="78" width="52" height="16" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.7"/>
                  <rect x="-28" y="92" width="56" height="8" fill="url(#stoneDark)"/>
                </g>

                <!-- Lower Outer Twin Chhatri Pavilions -->
                <g transform="translate(88, 250)">
                  <line x1="0" y1="0" x2="0" y2="14" stroke="#9e6b4f" stroke-width="1.5"/>
                  <circle cx="0" cy="8" r="2" fill="#d39666"/>
                  <path d="M-16 32 C-18 22 -10 14 0 12 C10 14 18 22 16 32 Z" fill="url(#domeGrad)" stroke="#a87657" stroke-width="0.7"/>
                  <polygon points="-24,35 24,35 20,42 -20,42" fill="url(#stoneDark)"/>
                  <rect x="-21" y="32" width="42" height="4" fill="url(#stoneLight)"/>
                  <rect x="-15" y="42" width="3.5" height="32" fill="url(#stoneMid)"/>
                  <rect x="-5" y="42" width="3" height="32" fill="url(#stoneLight)"/>
                  <rect x="2" y="42" width="3" height="32" fill="url(#stoneLight)"/>
                  <rect x="11.5" y="42" width="3.5" height="32" fill="url(#stoneMid)"/>
                  <rect x="-22" y="74" width="44" height="14" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.7"/>
                </g>

                <g transform="translate(432, 250)">
                  <line x1="0" y1="0" x2="0" y2="14" stroke="#9e6b4f" stroke-width="1.5"/>
                  <circle cx="0" cy="8" r="2" fill="#d39666"/>
                  <path d="M-16 32 C-18 22 -10 14 0 12 C10 14 18 22 16 32 Z" fill="url(#domeGrad)" stroke="#a87657" stroke-width="0.7"/>
                  <polygon points="-24,35 24,35 20,42 -20,42" fill="url(#stoneDark)"/>
                  <rect x="-21" y="32" width="42" height="4" fill="url(#stoneLight)"/>
                  <rect x="-15" y="42" width="3.5" height="32" fill="url(#stoneMid)"/>
                  <rect x="-5" y="42" width="3" height="32" fill="url(#stoneLight)"/>
                  <rect x="2" y="42" width="3" height="32" fill="url(#stoneLight)"/>
                  <rect x="11.5" y="42" width="3.5" height="32" fill="url(#stoneMid)"/>
                  <rect x="-22" y="74" width="44" height="14" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.7"/>
                </g>

                <!-- Grand Wide Cornice & Corbel Row -->
                <rect x="108" y="274" width="304" height="9" rx="1.5" fill="url(#stoneLight)" stroke="#a87657" stroke-width="0.8"/>
                <polygon points="104,283 416,283 404,296 116,296" fill="url(#stoneDark)"/>
                <g fill="#7d4f3c" opacity="0.82">
                  <rect x="122" y="295" width="5" height="8"/><rect x="136" y="295" width="5" height="8"/>
                  <rect x="150" y="295" width="5" height="8"/><rect x="164" y="295" width="5" height="8"/>
                  <rect x="178" y="295" width="5" height="8"/><rect x="192" y="295" width="5" height="8"/>
                  <rect x="206" y="295" width="5" height="8"/><rect x="220" y="295" width="5" height="8"/>
                  <rect x="234" y="295" width="5" height="8"/><rect x="248" y="295" width="5" height="8"/>
                  <rect x="262" y="295" width="5" height="8"/><rect x="276" y="295" width="5" height="8"/>
                  <rect x="290" y="295" width="5" height="8"/><rect x="304" y="295" width="5" height="8"/>
                  <rect x="318" y="295" width="5" height="8"/><rect x="332" y="295" width="5" height="8"/>
                  <rect x="346" y="295" width="5" height="8"/><rect x="360" y="295" width="5" height="8"/>
                  <rect x="374" y="295" width="5" height="8"/><rect x="388" y="295" width="5" height="8"/>
                </g>

                <!-- Main Gateway Facade -->
                <rect x="120" y="298" width="280" height="168" fill="url(#stoneLight)" stroke="#a87657" stroke-width="1"/>
                <rect x="120" y="298" width="44" height="168" fill="url(#stoneMid)" stroke="#a87657" stroke-width="0.8"/>
                <rect x="356" y="298" width="44" height="168" fill="url(#stoneMid)" stroke="#a87657" stroke-width="0.8"/>

                <path d="M132 436 L132 372 Q142 356 152 372 L152 436 Z" fill="#a87657" opacity="0.45"/>
                <rect x="128" y="346" width="28" height="7" fill="url(#stoneDark)" opacity="0.6"/>
                <path d="M368 436 L368 372 Q378 356 388 372 L388 436 Z" fill="#a87657" opacity="0.45"/>
                <rect x="364" y="346" width="28" height="7" fill="url(#stoneDark)" opacity="0.6"/>

                <rect x="176" y="312" width="168" height="154" fill="url(#stoneMid)" opacity="0.32" stroke="#a87657" stroke-width="0.8"/>
                <circle cx="198" cy="336" r="8" fill="#d9a57e" stroke="#9e6b4f" stroke-width="1"/>
                <circle cx="198" cy="336" r="3.5" fill="#f9e6cf"/>
                <circle cx="322" cy="336" r="8" fill="#d9a57e" stroke="#9e6b4f" stroke-width="1"/>
                <circle cx="322" cy="336" r="3.5" fill="#f9e6cf"/>

                <!-- Grand Scalloped Indo-Saracenic Archway -->
                <path d="M192 466 L192 384 Q192 362 206 350 Q216 336 232 332 Q246 318 260 315 Q274 318 288 332 Q304 336 314 350 Q328 362 328 384 L328 466 Z" fill="#9c6a4f" opacity="0.85"/>
                <path class="arch-glow" d="M200 466 L200 388 Q200 368 212 356 Q222 343 236 339 Q248 326 260 323 Q272 326 284 339 Q298 343 308 356 Q320 368 320 388 L320 466 Z" fill="url(#archSky)"/>
                <!-- Distant Minaret Silhouette visible inside Arch -->
                <g fill="#c9a8d4" opacity="0.48">
                  <rect x="266" y="382" width="14" height="84"/>
                  <rect x="264" y="378" width="18" height="4"/>
                  <path d="M266 378 C266 368 270 362 273 360 C276 362 280 368 280 378 Z"/>
                  <line x1="273" y1="350" x2="273" y2="360" stroke="#c9a8d4" stroke-width="1.5"/>
                  <rect x="236" y="422" width="18" height="44" opacity="0.6"/>
                </g>
              </g>
            </svg>
          </div>

          <!-- Your Transparent Portrait Cutout -->
          <div class="portrait__figure">
            <img src="assets/DR.png" alt="Shree Deven Rabari — Founder &amp; Visionary Leader">
          </div>

          <!-- Sweeping 3D Layered Purple & Gold Silk Waves -->
          <div class="portrait__waves" aria-hidden="true">
            <svg viewBox="0 0 600 320" preserveAspectRatio="none" xmlns="http://www.w3.org/2000/svg">
              <defs>
                <linearGradient id="waveGradBack" x1="0" y1="0" x2="1" y2="1">
                  <stop offset="0%" stop-color="#9333ea" stop-opacity="0.72"/>
                  <stop offset="50%" stop-color="#6d28d9" stop-opacity="0.92"/>
                  <stop offset="100%" stop-color="#3b0764" stop-opacity="1"/>
                </linearGradient>
                <linearGradient id="waveGradFront" x1="0" y1="0" x2="1" y2="1">
                  <stop offset="0%" stop-color="#581c87"/>
                  <stop offset="55%" stop-color="#4c1d95"/>
                  <stop offset="100%" stop-color="#2e1065"/>
                </linearGradient>
                <linearGradient id="goldRibbon" x1="0" y1="0" x2="1" y2="0">
                  <stop offset="0%" stop-color="#f97316" stop-opacity="0.85"/>
                  <stop offset="38%" stop-color="#fbbf24"/>
                  <stop offset="72%" stop-color="#f97316" stop-opacity="0.25"/>
                  <stop offset="100%" stop-color="#fbbf24" stop-opacity="0"/>
                </linearGradient>
              </defs>
              <!-- <path class="wave-back" d="M-20,66 C90,10 185,120 310,92 C430,64 510,18 620,60 L620,330 L-20,330 Z" fill="url(#waveGradBack)"/> -->
              <path class="wave-gold" d="M-20,92 C85,40 185,126 300,106 C415,86 500,32 620,82" fill="none" stroke="url(#goldRibbon)" stroke-width="5.5" stroke-linecap="round"/>
              <path class="wave-mid" d="M-20,118 C110,64 210,148 345,112 C455,82 535,44 620,96 L620,330 L-20,330 Z" fill="url(#waveGradFront)"/>
              <!-- <path d="M235,146 Q300,134 365,146" fill="none" stroke="url(#goldRibbon)" stroke-width="3" stroke-linecap="round" opacity="0.9"/> -->
            </svg>
          </div>

          <!-- Caption: Laurels + Name + Role + Quote + 4 Service Pillars -->
          <figcaption class="portrait__caption">
            <div class="portrait__name-row">
              <svg class="laurel" viewBox="0 0 48 64" fill="currentColor" aria-hidden="true">
                <path d="M34 58 C18 48 12 30 20 8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                <ellipse cx="18" cy="14" rx="5.5" ry="2.6" transform="rotate(-48 18 14)"/>
                <ellipse cx="26" cy="17" rx="5.2" ry="2.4" transform="rotate(-10 26 17)"/>
                <ellipse cx="14" cy="24" rx="5.8" ry="2.7" transform="rotate(-55 14 24)"/>
                <ellipse cx="23" cy="28" rx="5.4" ry="2.5" transform="rotate(-16 23 28)"/>
                <ellipse cx="13" cy="36" rx="5.8" ry="2.7" transform="rotate(-44 13 36)"/>
                <ellipse cx="23" cy="39" rx="5.4" ry="2.5" transform="rotate(-6 23 39)"/>
                <ellipse cx="17" cy="48" rx="5.6" ry="2.7" transform="rotate(-28 17 48)"/>
                <ellipse cx="26" cy="49" rx="5.2" ry="2.4" transform="rotate(8 26 49)"/>
              </svg>

              <strong class="portrait__name">Shree Deven Rabari</strong>

              <svg class="laurel laurel--right" viewBox="0 0 48 64" fill="currentColor" aria-hidden="true">
                <path d="M34 58 C18 48 12 30 20 8" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round"/>
                <ellipse cx="18" cy="14" rx="5.5" ry="2.6" transform="rotate(-48 18 14)"/>
                <ellipse cx="26" cy="17" rx="5.2" ry="2.4" transform="rotate(-10 26 17)"/>
                <ellipse cx="14" cy="24" rx="5.8" ry="2.7" transform="rotate(-55 14 24)"/>
                <ellipse cx="23" cy="28" rx="5.4" ry="2.5" transform="rotate(-16 23 28)"/>
                <ellipse cx="13" cy="36" rx="5.8" ry="2.7" transform="rotate(-44 13 36)"/>
                <ellipse cx="23" cy="39" rx="5.4" ry="2.5" transform="rotate(-6 23 39)"/>
                <ellipse cx="17" cy="48" rx="5.6" ry="2.7" transform="rotate(-28 17 48)"/>
                <ellipse cx="26" cy="49" rx="5.2" ry="2.4" transform="rotate(8 26 49)"/>
              </svg>
            </div>

            <em class="portrait__role">Founder &amp; Visionary Leader</em>
            <q class="portrait__quote">“Service to humanity is devotion to the divine.”</q>

          </figcaption>

        <!-- </div> -->
        
        <!-- /.portrait-shell -->
      </figure>
    </div><!-- /.portrait-stage -->

  </div>
</section>

  <!-- ===== CIVIC SERVICES ===== -->
  <section class="section section--bordered" id="services">
    <div class="container">

      <div class="section__head">
        <div>
          <span class="eyebrow">મોરબી સેવા સંકલ્પ • CIVIC DESKS</span>
          <h2>તાત્કાલિક નાગરિક સેવાઓ (Direct Community Assistance)</h2>
        </div>
        <p class="section__note">મોરબી જિલ્લામાં ૨૪ કલાક અવિરત કાર્યરત ઇમરજન્સી સેવાઓ અને સહાયતા કેન્દ્ર.</p>
      </div>

      <div class="grid grid--4">

        <article class="service service--red">
          <span class="service__icon"><i class="fa-solid fa-droplet"></i></span>
          <small>URGENT SOS</small>
          <h3>Blood Support</h3>
          <p>Rapid on-call donor dispatch across Morbi Civil &amp; Saurashtra.</p>
          <a href="bloodhub.php">Request Donor <i class="fa-solid fa-arrow-right"></i></a>
        </article>

        <article class="service service--purple">
          <span class="service__icon"><i class="fa-solid fa-hand-holding-heart"></i></span>
          <small>CIVIC CADRE</small>
          <h3>Register Donor</h3>
          <p>Join 6,200+ local youth donors ready for emergency response.</p>
          <a href="bloodhub.php">Sign Up Today <i class="fa-solid fa-arrow-right"></i></a>
        </article>

        <article class="service service--green">
          <span class="service__icon"><i class="fa-solid fa-people-group"></i></span>
          <small>VOLUNTEERS</small>
          <h3>Youth Force</h3>
          <p>Active grassroots volunteering in healthcare and disaster relief.</p>
          <a href="volunteers.php">Join the Team <i class="fa-solid fa-arrow-right"></i></a>
        </article>

        <article class="service service--orange">
          <span class="service__icon"><i class="fa-solid fa-graduation-cap"></i></span>
          <small>WELFARE</small>
          <h3>Civic Aid Desk</h3>
          <p>Educational scholarships, orphan care, and rural health aid.</p>
          <a href="#contact">Contact Welfare <i class="fa-solid fa-arrow-right"></i></a>
        </article>

      </div>
    </div>
  </section>

  <!-- ===== ABOUT TEASER ===== -->
  <section class="section section--bordered">
    <div class="container home-about">

      <div>
        <span class="eyebrow">અમારા વિશે • ABOUT US</span>
        <h2>નાનેરા છોડથી વટવૃક્ષ સુધીની સેવાયાત્રા</h2>

        <p>
          SPEAK • ACT • CHANGE ના જીવનમંત્ર સાથે ૨૦૦૭ માં મોરબીમાં મેન્ટોર શ્રી દેવેનભાઈ એન. ગીડ (રબારી)
          દ્વારા યંગ ઈન્ડીયા ગ્રુપની સ્થાપના કરવામાં આવી. શિક્ષણ, ખેલકુદ, સંસ્કૃતિ અને જનહિત સેવાના
          ૭૯ જેટલા પ્રકલ્પોનું અમલીકરણ કરી ગ્રુપે મોરબી–સૌરાષ્ટ્ર–કચ્છ સહિત સમગ્ર રાષ્ટ્રમાં ગુજરાતને ગૌરવ અપાવ્યું છે.
        </p>

        <p>
          યંગ ઈન્ડીયા ગ્રુપ પબ્લિસિટી નહીં, જરૂરિયાતમંદોની પ્રાયોરિટીનો પર્યાય છે. અમારી ટીમ – અમારી થીમ –
          અમારા મિશનમાં જોડાય તે દરેક યંગ ઈન્ડીયા ગ્રુપનો સદસ્ય છે.
        </p>

        <a href="about.php" class="btn btn--purple">
          વધુ જાણો (Read Full Story) <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div>

      <div class="home-facts">
        <div class="home-fact"><strong>2007</strong><span>સ્થાપના વર્ષ</span></div>
        <div class="home-fact"><strong>79+</strong><span>જનહિત સેવા પ્રકલ્પો</span></div>
        <div class="home-fact"><strong>80G</strong><span>કરમુક્તિ પાત્ર યોગદાન</span></div>
        <div class="home-fact"><strong>Dr.</strong><span>માનદ ડોક્ટરેટ ડિગ્રી</span></div>
      </div>

    </div>
  </section>

  <!-- ===== ORGANIZATION VISION ===== -->
<section class="section section--bordered organization-vision" id="vision">
  <div class="container">
    <div class="organization-vision__intro">
      <span class="eyebrow">અમારું વિઝન • OUR VISION</span>
      <p class="organization-vision__lead">
        માનવસેવા • સામાજિક ઉત્થાન • રાષ્ટ્રનિર્માણ
      </p>
      <p>
        દેવેન રબારી ફાઉન્ડેશન દ્વારા સંચાલિત યંગ ઇન્ડિયા ગ્રુપ, મોરબી,
        માનવસેવા, સામાજિક જવાબદારી, રાષ્ટ્રીય એકતા અને સર્વાંગી સમાજવિકાસના
        ઉદ્દેશ સાથે સેવાકીય પ્રવૃત્તિઓનું આયોજન અને અમલીકરણ કરતું સામાજિક સંગઠન છે.
      </p>
    </div>

    <div class="organization-vision__content">
      <article class="organization-vision__article">
        <h3>સન્માનપૂર્ણ અને સમાનતાપૂર્ણ સમાજનું નિર્માણ</h3>

        <p>
          સંસ્થાનું મુખ્ય વિઝન સમાજના દરેક વર્ગને સન્માનપૂર્ણ જીવન, શિક્ષણ,
          આરોગ્ય, સમાન તકો અને સામાજિક સુરક્ષા પ્રાપ્ત થાય તે માટે સકારાત્મક
          અને પરિણામલક્ષી પ્રયાસો કરવાનું છે. ખાસ કરીને આર્થિક અને સામાજિક રીતે
          વંચિત પરિવારો, બાળકો, મહિલાઓ, વડીલો, દિવ્યાંગ વ્યક્તિઓ અને જરૂરિયાતમંદ
          નાગરિકોના જીવનધોરણમાં ગુણાત્મક સુધારો લાવવા સંસ્થા પ્રતિબદ્ધ છે.
        </p>

        <p>
          આ ઉદ્દેશને સાકાર કરવા શિક્ષણસહાય, બાળવિકાસ, આરોગ્યસેવા, અન્નસેવા,
          એમ્બ્યુલન્સ તથા હોસ્પિટલ સેવાઓ, તબીબી નિદાન કેમ્પો, રક્તદાન, અંગદાન
          અને દેહદાન અંગે જનજાગૃતિ, મહિલા સશક્તીકરણ, વંચિત વિસ્તારોના ઉત્થાન
          તથા સામાજિક સમરસતાને પ્રોત્સાહન આપતી પ્રવૃત્તિઓ હાથ ધરવામાં આવે છે.
        </p>

        <h3>બાળકોના વિકાસ અને ઉજ્જવળ ભવિષ્ય માટે</h3>

        <p>
          બાળકોના સર્વાંગી વિકાસને વિશેષ પ્રાથમિકતા આપીને સરકારી શાળાઓ અને
          વંચિત વિસ્તારોના વિદ્યાર્થીઓ માટે “આનંદની સફર”, શૈક્ષણિક સહાય,
          મનોરંજનાત્મક કાર્યક્રમો તથા સામાજિક વ્યવહાર, શિષ્ટાચાર અને વ્યક્તિત્વ
          વિકાસને પ્રોત્સાહિત કરતી પ્રવૃત્તિઓ યોજવામાં આવે છે. સંસ્થાનો અભિગમ
          માત્ર સહાય પૂરી પાડવાનો નહીં, પરંતુ બાળકોમાં આત્મવિશ્વાસ, સ્વાભિમાન
          અને ઉજ્જવળ ભવિષ્ય માટેની પ્રેરણા વિકસાવવાનો છે.
        </p>

        <h3>આરોગ્ય, પોષણ અને માનવકલ્યાણ</h3>

        <p>
          “જીવનરક્ષા અભિયાન” તથા “લોહીમાં છે માનવતા” જેવા અભિયાનો દ્વારા
          આરોગ્યસેવા, રક્તદાન અને જીવનરક્ષક પ્રવૃત્તિઓને પ્રોત્સાહન આપવામાં
          આવે છે. દૈનિક ભોજનસેવા, ગર્ભવતી મહિલાઓ માટે પોષણસહાય, વૃદ્ધાશ્રમો,
          અનાથાશ્રમો અને વિશેષ જરૂરિયાત ધરાવતા બાળકો માટેના સેવાકીય કાર્યક્રમો
          પણ સંસ્થાની કામગીરીનો મહત્વપૂર્ણ ભાગ છે.
        </p>

        <h3>કોરોના મહામારી દરમિયાન સેવા</h3>

        <p>
          કોરોના મહામારી દરમિયાન સર્વ સમાજના નાગરિકો માટે હંગામી ધોરણે
          આધુનિક સુવિધાઓ ધરાવતી હોસ્પિટલ કાર્યરત કરી આશરે ૧,૨૭૪ દર્દીઓને
          સારવારસેવા પૂરી પાડવામાં આવી હતી. મોરબી જિલ્લામાં અંદાજે
          ૧,૬૦,૦૦૦થી વધુ રાશનકીટનું વિતરણ કરવામાં આવ્યું હતું. લોકડાઉન દરમિયાન
          દરરોજ આશરે ૪,૫૦૦ શ્રમિકો અને જરૂરિયાતમંદ નાગરિકો માટે ભોજનવ્યવસ્થા
          કરવામાં આવી હતી. દવાઓ, ઓક્સિજન અને સારવારસહાય દ્વારા સંસ્થાએ
          સંકટના સમયમાં માનવીય જવાબદારી નિભાવી.
        </p>

        <h3>રાષ્ટ્રપ્રેમ અને જવાબદાર નાગરિકતા</h3>

        <p>
          સ્વાતંત્ર્ય દિવસ, પ્રજાસત્તાક દિવસ, શહીદ દિવસો તથા અન્ય રાષ્ટ્રીય
          પ્રસંગોએ કાર્યક્રમો યોજીને અમર શહીદોના બલિદાનને સન્માન આપવામાં આવે
          છે. યુવા પેઢીમાં રાષ્ટ્રપ્રેમ, શિસ્ત, નૈતિક મૂલ્યો, નેતૃત્વક્ષમતા
          અને સામાજિક જવાબદારી વિકસાવવા સંસ્થા સતત પ્રયત્નશીલ છે.
        </p>

        <h3>દીર્ઘકાલીન વિઝન</h3>

        <p>
          સેવાકીય પ્રવૃત્તિઓને વધુ સુવ્યવસ્થિત, વ્યાપક અને અસરકારક બનાવી
          સમાજના અંતિમ જરૂરિયાતમંદ વ્યક્તિ સુધી પહોંચવું એ સંસ્થાનું દીર્ઘકાલીન
          વિઝન છે. માનવતા, સમાનતા, પારદર્શિતા, સહભાગિતા અને રાષ્ટ્રહિતના
          મૂલ્યોના આધારે સ્વસ્થ, શિક્ષિત, સંસ્કારસભર, આત્મનિર્ભર અને સામાજિક
          રીતે જવાબદાર સમાજના નિર્માણમાં યોગદાન આપવું એ સંસ્થાનું મુખ્ય ધ્યેય છે.
        </p>
      </article>

      <aside class="organization-vision__aside">
        <h3>સેવાની અસર</h3>
        <p>
          માનવકલ્યાણ અને જરૂરિયાતમંદ નાગરિકોની સહાય માટે સંસ્થા વિવિધ
          સેવાકીય પહેલો દ્વારા કાર્યરત છે.
        </p>

        <div class="organization-vision__numbers">
          <div class="organization-vision__number">
            <strong>૧,૨૭૪</strong>
            <span>મહામારી દરમિયાન સારવારસેવા મેળવનાર દર્દીઓ</span>
          </div>
          <div class="organization-vision__number">
            <strong>૧.૬ લાખ+</strong>
            <span>વિતરિત રાશનકીટ</span>
          </div>
          <div class="organization-vision__number">
            <strong>૪,૫૦૦</strong>
            <span>લોકડાઉન દરમિયાન દરરોજ ભોજન મેળવનાર લોકો (આશરે)</span>
          </div>
        </div>

        <h3 style="margin-top:24px">અમારી સેવાકીય પહેલો</h3>
        <ul>
          <li>શિક્ષણસહાય અને “આનંદની સફર”</li>
          <li>આરોગ્યસેવા અને તબીબી નિદાન કેમ્પો</li>
          <li>રક્તદાન અને જીવનરક્ષક પ્રવૃત્તિઓ</li>
          <li>અન્નસેવા અને પોષણસહાય</li>
          <li>મહિલા સશક્તીકરણ અને સામાજિક સમરસતા</li>
          <li>રાષ્ટ્રપ્રેમ, નેતૃત્વ અને નાગરિક જવાબદારી</li>
        </ul>
      </aside>
    </div>

  </div>
</section>

  <!-- ===== IMPACT STATS ===== -->
  <section class="impact">
    <div class="container">

      <div class="impact__head">
        <span class="eyebrow eyebrow--light">DECADE OF GROUND REALITIES &amp; DEVOTION</span>
        <h2>Our Collective Civic Footprint in Morbi</h2>
      </div>

      <div class="grid grid--4">

        <div class="stat">
          <span class="stat__icon"><i class="fa-solid fa-droplet"></i></span>
          <strong class="stat__number"><span data-count="15400">15,400</span>+</strong>
          <h3>Blood Units Donated</h3>
          <p>Lives supported in Morbi Civil &amp; Saurashtra</p>
        </div>

        <div class="stat">
          <span class="stat__icon"><i class="fa-solid fa-people-group"></i></span>
          <strong class="stat__number"><span data-count="6200">6,200</span>+</strong>
          <h3>Active Youth Volunteers</h3>
          <p>Grassroots cadre across 85 villages</p>
        </div>

        <div class="stat">
          <span class="stat__icon"><i class="fa-solid fa-briefcase-medical"></i></span>
          <strong class="stat__number"><span data-count="45">45</span>+</strong>
          <h3>Rural Health &amp; Eye Camps</h3>
          <p>Free checkups, spectacles, and medicines</p>
        </div>

        <div class="stat">
          <span class="stat__icon"><i class="fa-solid fa-gauge-high"></i></span>
          <strong class="stat__number">&lt;15 Mins</strong>
          <h3>Emergency Match Time</h3>
          <p>Average rapid SOS response in Morbi urban limits</p>
        </div>

      </div>
    </div>
  </section>

  <!-- ===== FEATURED DRIVES ===== -->
  <section class="section" id="drives">
    <div class="container">

      <div class="section__head section__head--line">
        <div>
          <span class="eyebrow">GROUND INITIATIVES</span>
          <h2>Featured Community Drives</h2>
        </div>
        <a href="activities.php" class="link-arrow">
          View Archive <i class="fa-solid fa-arrow-right"></i>
        </a>
      </div>

      <div class="grid grid--3">
     
<?php if (!empty($featuredActivities)): ?>
          <?php foreach ($featuredActivities as $activity): ?>
            <?php
              $translatedTitle = trim((string) ($activity['gujarati_title'] ?? ''));
              $title = $translatedTitle !== ''
                  ? $translatedTitle
                  : (string) $activity['original_title'];

              $translatedDescription = trim(
                  (string) ($activity['gujarati_short_description'] ?? '')
              );

              if ($translatedDescription === '') {
                  $translatedDescription = trim(
                      strip_tags((string) (
                          $activity['gujarati_description']
                          ?: $activity['original_description']
                      ))
                  );
              }

              $description = function_exists('mb_substr')
                  ? mb_substr($translatedDescription, 0, 180, 'UTF-8')
                  : substr($translatedDescription, 0, 180);

              $image = trim((string) ($activity['featured_image'] ?? ''));
              if ($image === '') {
                  $image = 'assets/photos/02.jpg';
              }

              $activityDate = '';
              try {
                  $activityDate = (new DateTime(
                      (string) $activity['activity_date']
                  ))->format('d M Y');
              } catch (Throwable $e) {
                  $activityDate = '';
              }
            ?>
            <article class="drive">
              <div class="drive__image">
                <img
                  src="<?= homeEscape($image) ?>"
                  alt="<?= homeEscape($title) ?>"
                  loading="lazy"
                >
                <span class="drive__badge">
                  <?= homeEscape(homeActivityCategoryGujarati((string) $activity['category'])) ?>
                </span>
              </div>

              <div class="drive__body">
                <small>
                  <?= homeEscape((string) $activity['area']) ?>
                  <?php if ($activityDate !== ''): ?>
                    · <?= homeEscape($activityDate) ?>
                  <?php endif; ?>
                </small>

                <h3 lang="gu"><?= homeEscape($title) ?></h3>
                <p lang="gu"><?= homeEscape($description) ?></p>

                <div class="drive__footer">
                  <span class="tag tag--medical">
                    <?= homeEscape(homeActivityCategoryGujarati((string) $activity['category'])) ?>
                  </span>
                  <a href="activity/template.php?id=<?= (int) $activity['id'] ?>">
                    વધુ વાંચો <i class="fa-solid fa-chevron-right"></i>
                  </a>
                </div>
              </div>
            </article>
          <?php endforeach; ?>
        <?php else: ?>
          <p lang="gu">હાલમાં કોઈ પ્રકાશિત પ્રવૃત્તિ ઉપલબ્ધ નથી.</p>
        <?php endif; ?>
      </div>
    </div>
  </section>

  <!-- ===== OUR JOURNEY (SERVICE JOURNEY & VISION) - NEW SECTION ===== -->
  <section class="section section--bordered organization-vision" id="journey">
    <div class="container">

      <div class="organization-vision__intro">
        <span class="eyebrow">અમારી સેવાયાત્રા • OUR JOURNEY</span>
        <p class="organization-vision__lead">
          માનવતા અમારો ધર્મ, સેવા અમારો સંકલ્પ, રાષ્ટ્રપ્રેમ અમારી પ્રેરણા અને રાષ્ટ્રનિર્માણ અમારું ધ્યેય.
        </p>
      </div>

      <div class="organization-vision__content">
        <article class="organization-vision__article">

          <h3>વંચિત બાળકો માટે આનંદ, શિક્ષણ અને સંસ્કાર</h3>

          <p>
            બાળકોના જીવનમાં આનંદ, આત્મવિશ્વાસ અને ઉજ્જવળ ભવિષ્યની આશા જગાવવી અમારી સેવાયાત્રાનું મહત્ત્વપૂર્ણ કાર્યક્ષેત્ર છે. સરકારી શાળાઓ અને વંચિત વિસ્તારોનાં બાળકો માટે “આનંદની સફર” અંતર્ગત જોય રાઇડ, ફિલ્મ દર્શન, વિશેષ ભોજન અને તહેવારોની ઉજવણી જેવા કાર્યક્રમો યોજવામાં આવે છે. બાળકોને પ્રતિષ્ઠિત હોટલો અને રેસ્ટોરન્ટમાં ભોજન દ્વારા સ્વચ્છતા, શિષ્ટાચાર, ટેબલ મેનર્સ અને જીવનમૂલ્યોનો પ્રત્યક્ષ અનુભવ મળે તેવા પ્રયાસો કરવામાં આવે છે.
          </p>

          <p>
            જરૂરિયાતમંદ વિદ્યાર્થીઓને શૈક્ષણિક સહાય, ફી ભરવામાં સહયોગ, શૈક્ષણિક સામગ્રી તથા વંચિત વિસ્તારોનાં બાળકોને આરોગ્ય અને સ્વચ્છતા કિટ પૂરી પાડીને તેમના વ્યક્તિત્વ વિકાસ અને આત્મવિશ્વાસને પ્રોત્સાહન આપવામાં આવે છે. અમારો વિશ્વાસ છે કે દરેક બાળકને સપનાં જોવાની અને તેને સાકાર કરવાની સમાન તક મળવી જોઈએ.
          </p>

          <h3>આરોગ્યસેવા, અન્નસેવા અને જીવનરક્ષા</h3>

          <p>
            માનવજીવન અમૂલ્ય છે અને યોગ્ય સમયે મળેલી સારવાર કે સહાય કોઈ પરિવાર માટે નવી આશા બની શકે છે. આ ભાવના સાથે સંસ્થા દ્વારા આરોગ્ય કેમ્પ, તબીબી માર્ગદર્શન, દવાઓ અને સારવારસહાય, એમ્બ્યુલન્સ તથા હોસ્પિટલ સંબંધિત સેવાઓ અને જરૂરિયાતમંદ પરિવારો માટે વિવિધ આરોગ્યલક્ષી પ્રવૃત્તિઓ હાથ ધરવામાં આવે છે.
          </p>

          <p>
            “લોહીમાં છે માનવતા” અભિયાન અને રક્તદાન શિબિરો દ્વારા સ્વૈચ્છિક રક્તદાનને પ્રોત્સાહન આપવામાં આવે છે. અંગદાન-દેહદાન અંગે જાગૃતિ, સરકારી હોસ્પિટલોમાં દર્દીઓ અને તેમના સ્વજનો માટે ભોજનસેવા, જરૂરિયાતમંદ ગર્ભવતી મહિલાઓ માટે પોષણસહાય તથા વૃદ્ધાશ્રમો, અનાથાશ્રમો અને વિશેષ જરૂરિયાત ધરાવતા બાળકો માટે સેવાકીય કાર્યક્રમો પણ અમારી પ્રવૃત્તિઓનો ભાગ છે.
          </p>

          <p>
            દૈનિક અન્નસેવા અને જરૂરિયાતમંદ પરિવારોને જીવનજરૂરી સહાય દ્વારા અમે માનવતાની ભાવનાને જીવંત રાખવાનો પ્રયાસ કરીએ છીએ. સેરિબ્રલ પાલ્સી (CP) ધરાવતા બાળકો અને અન્ય દિવ્યાંગજનો માટે વિશેષ કાર્યક્રમો તથા સંવેદનશીલ સહયોગ દ્વારા દરેક વ્યક્તિના ગૌરવ અને આનંદના અધિકારને મહત્ત્વ આપવામાં આવે છે.
          </p>

          <h3>આપત્તિના સમયમાં માનવતાનો સાથ</h3>

          <p>
            કોરોના મહામારીના અત્યંત કપરા સમયમાં સંસ્થા દ્વારા અસ્થાયી આધુનિક સુવિધાયુક્ત હોસ્પિટલની વ્યવસ્થા, દર્દીઓ માટે સારવારસેવા, રાશનકીટ વિતરણ, ભોજન, દવાઓ, ઓક્સિજન અને અન્ય આવશ્યક સહાય માટે પ્રયાસો કરવામાં આવ્યા હતા. આ સેવાકાર્યોનો મુખ્ય હેતુ મુશ્કેલીમાં મુકાયેલા નાગરિકો અને પરિવારોને સમયસર સહયોગ પૂરો પાડવાનો હતો.
          </p>

          <p>
            આપત્તિ અને સંકટના સમયમાં જરૂરિયાતમંદ લોકોની પડખે ઊભા રહેવું એ અમારી સામાજિક જવાબદારીનો અભિન્ન ભાગ છે. અમારો વિશ્વાસ છે કે સંકટના સમયે માનવતા જ સૌથી મોટો ધર્મ છે અને નિઃસ્વાર્થ સેવા એ રાષ્ટ્રપ્રેમનું જીવંત સ્વરૂપ છે.
          </p>

          <h3>યુવા શક્તિ, નારી સશક્તીકરણ અને રાષ્ટ્રનિર્માણ</h3>

          <p>
            યુવાનો દેશના વર્તમાન અને ભવિષ્યના ઘડવૈયા છે. પોલીસ ભરતી તથા અન્ય સરકારી સેવાઓની તૈયારી કરતા યુવાનોને માર્ગદર્શન, શારીરિક તાલીમ, વ્યક્તિત્વ વિકાસ, નેતૃત્વ, શિસ્ત અને નશામુક્તિ અંગે જાગૃતિ આપવાના પ્રયાસો કરવામાં આવે છે. અમારું ધ્યેય યુવાનોમાં માત્ર કારકિર્દીની સફળતા જ નહીં, પરંતુ ચારિત્ર્ય, કર્તવ્યનિષ્ઠા અને સામાજિક જવાબદારીની ભાવના વિકસાવવાનું પણ છે.
          </p>

          <p>
            મહિલાઓની સુરક્ષા, સન્માન, સમાન અવસર અને સશક્તીકરણને પ્રોત્સાહન આપવું પણ અમારી કાર્યદિશાનો મહત્ત્વપૂર્ણ ભાગ છે. સંકલ્પ નવરાત્રી મહોત્સવ સહિત વિવિધ સાંસ્કૃતિક કાર્યક્રમો દ્વારા મહિલાઓની સામાજિક સહભાગિતા, સંસ્કૃતિ અને સન્માનને પ્રોત્સાહિત કરવામાં આવે છે.
          </p>

          <h3>સંસ્કૃતિ, સંસ્કાર અને સામાજિક સમરસતા</h3>

          <p>
            નવરાત્રી, જન્માષ્ટમી, દિવાળી, ઉત્તરાયણ અને અન્ય રાષ્ટ્રીય, ધાર્મિક તથા સાંસ્કૃતિક પર્વોની ઉજવણી દ્વારા સંસ્થા ભારતીય સંસ્કૃતિ, પરંપરા, સંસ્કાર અને સામૂહિક એકતાના મૂલ્યોને પ્રોત્સાહન આપે છે. સ્વાતંત્ર્ય દિવસ, પ્રજાસત્તાક દિવસ અને શહીદ દિવસો નિમિત્તે શ્રદ્ધાંજલિ, જનજાગૃતિ અને સેવાકીય કાર્યક્રમો દ્વારા રાષ્ટ્રપ્રેમ તથા નાગરિક કર્તવ્યની ભાવનાને જીવંત રાખવાનો પ્રયાસ થાય છે.
          </p>

          <p>
            સૈનિકો, પોલીસકર્મીઓ, સફાઈ કર્મયોગીઓ અને જાહેરસેવામાં કાર્યરત કર્મચારીઓ પ્રત્યે સન્માન વ્યક્ત કરવાની પ્રવૃત્તિઓ પણ અમારી વિચારધારાનો ભાગ છે. જાતિ, ધર્મ, વર્ગ કે આર્થિક સ્થિતિના ભેદભાવથી ઉપર ઊઠીને દરેક વ્યક્તિને માનવીય ગૌરવ સાથે સ્વીકારવી એ અમારી સેવાયાત્રાનું મૂળ તત્ત્વ છે.
          </p>

          <h3>અમારું ભવિષ્યદર્શન</h3>

          <p>
            આગામી સમયમાં શિક્ષણ અને કૌશલ્ય વિકાસ, આરોગ્યસેવા, યુવા નેતૃત્વ, મહિલા સશક્તીકરણ, પર્યાવરણ સંરક્ષણ, નશામુક્તિ, અંગદાન-દેહદાન જાગૃતિ, આપત્તિ વ્યવસ્થાપન અને જરૂરિયાતમંદ પરિવારોના સર્વાંગી ઉત્થાન માટે વધુ વ્યવસ્થિત અને લાંબા ગાળાના પ્રયાસો હાથ ધરવાનું અમારું ધ્યેય છે.
          </p>

          <p>
            અમે એવો સમાજ રચવા માગીએ છીએ, જ્યાં કોઈ બાળક અભાવને કારણે શિક્ષણથી વંચિત ન રહે, કોઈ વૃદ્ધ એકલતામાં ઉપેક્ષિત ન થાય, કોઈ યુવાન અવસરના અભાવે પાછળ ન રહી જાય અને કોઈ જરૂરિયાતમંદ પરિવાર માનવીય સહયોગથી વંચિત ન રહે.
          </p>

          <h3>સ્થાપક અને માર્ગદર્શકનો સંદેશ</h3>

          <blockquote class="organization-vision__quote">
            “મારે માત્ર એક સંસ્થાનો વિસ્તાર કરવો નથી; મારે માનવતાની ભાવનાને વધુ હૃદયો સુધી પહોંચાડવી છે. મારે માત્ર કાર્યક્રમોની સંખ્યા વધારવી નથી, પરંતુ એવા કાર્યો કરવા છે, જેનાથી લોકોના જીવનમાં વાસ્તવિક અને સકારાત્મક પરિવર્તન આવે.”
            <cite>
              — ડૉ. દેવેન રબારી
              <small>સ્થાપક અને માર્ગદર્શક, યંગ ઇન્ડિયા ગ્રુપ, મોરબી</small>
            </cite>
          </blockquote>

          <p>
            આ સેવાયાત્રા કોઈ એક વ્યક્તિની સિદ્ધિ નથી; તે સેવાભાવી કાર્યકરો, સ્વયંસેવકો, દાતાઓ અને સમાજના સહયોગથી આગળ વધતી સામૂહિક ચળવળ છે. આપનું સમયદાન, માર્ગદર્શન, જ્ઞાન, રક્તદાન કે આર્થિક સહયોગ કોઈના જીવનમાં આશાનું નવું કિરણ બની શકે છે.
          </p>

          <p><strong>આવો, માત્ર સારા સમાજની અપેક્ષા રાખવાને બદલે તેના નિર્માણમાં સક્રિય સહભાગી બનીએ.</strong></p>

          <p class="organization-vision__motto">“માનવ સેવા એ જ માધવ સેવા.”<br>જય હિંદ! જય ભારત!</p>

        </article>

        <aside class="organization-vision__aside">
          <h3>સેવાયાત્રા એક નજરે</h3>
          <p>
            નિઃસ્વાર્થ માનવસેવા, સામાજિક ઉત્થાન, રાષ્ટ્રપ્રેમ અને નાગરિક જવાબદારીના મૂલ્યો સાથે સતત કાર્યરત.
          </p>

          <div class="organization-vision__numbers">
            <div class="organization-vision__number">
              <strong>૧૭</strong>
              <span>વર્ષથી અવિરત માનવસેવા</span>
            </div>
            <div class="organization-vision__number">
              <strong>૭૯+</strong>
              <span>જનહિત સેવાના ૭૯ જેટલા પ્રકલ્પોનું અમલીકરણ</span>
            </div>
            <div class="organization-vision__number">
              <strong>૮૦</strong>
              <span>કરમુક્તિ પાત્ર યોગદાન</span>
            </div>
          </div>

          <h3 style="margin-top:24px">અમારા મુખ્ય સેવાક્ષેત્રો</h3>
          <ul>
            <li>વંચિત બાળકો માટે આનંદ, શિક્ષણ અને સંસ્કાર</li>
            <li>આરોગ્યસેવા, અન્નસેવા અને જીવનરક્ષા</li>
            <li>આપત્તિના સમયમાં માનવતાનો સાથ</li>
            <li>યુવા શક્તિ અને નારી સશક્તીકરણ</li>
            <li>સંસ્કૃતિ, સંસ્કાર અને સામાજિક સમરસતા</li>
            <li>દિવ્યાંગજનો માટે સંવેદનશીલ સહયોગ</li>
          </ul>
        </aside>
      </div>

    </div>
  </section>

  <!-- ===== VISION + TESTIMONIAL ===== -->
  <section class="section section--bordered">
    <div class="container vision">

      <div class="vision__card">
        <div class="vision__head">
          <img src="assets/logo.png" alt="" class="vision__logo">
          <div>
            <h3>Vision of Shri Deven Rabari</h3>
            <small>Founder • Young India Group</small>
          </div>
        </div>

        <blockquote>
          “We do not build institutions for name or fame; we gather the relentless
          energy of youth so no family in Morbi cries for a single unit of blood in
          the dead of the night. Leadership begins the second you choose to serve.”
        </blockquote>

        <div class="vision__foot">
          <span>સમાજ સેવા એ જ સાચી પ્રભુ ભક્તિ છે</span>
          <span>THE DEVEN RABARI FOUNDATION</span>
        </div>
      </div>

      <div class="vision__side">
        <div class="testimonial">
          <small><i class="fa-solid fa-quote-left"></i> CIVIC BENEFICIARY ACCOUNT</small>
          <p>
            “When my brother urgently needed rare AB-negative blood at 2 AM at Morbi
            Civil Hospital, the foundation helpline dispatched verified donors in under
            20 minutes. Their promptness saved his life.”
          </p>
          <div class="testimonial__foot">
            <div>
              <strong>Pravinbhai Patel</strong>
              <span>Shanala Road, Morbi</span>
            </div>
            <span class="verified"><i class="fa-solid fa-circle-check"></i> Verified Beneficiary</span>
          </div>
        </div>

        <div class="transparency">
          <span class="transparency__icon"><i class="fa-solid fa-building-columns"></i></span>
          <div>
            <strong>Uncompromising Civic Transparency</strong>
            <small>Audited non-profit governance compliant with Gujarat Public Charitable Trust norms.</small>
          </div>
        </div>
      </div>

    </div>
  </section>

  <!-- ===== CONTACT / HQ ===== -->
  <section class="section" id="contact">
    <div class="container">
      <div class="hq">

        <div class="hq__info">
          <div class="hq__tags">
            <span class="tag tag--purple">STATUTORY CREDENTIALS</span>
            <span class="hq__govt">GOVT. OF GUJARAT REGISTRATION</span>
          </div>

          <h2>Young India Group Central Headquarters &amp; Operations Desk</h2>

          <p>
            Registered Public Charitable Trust No: <strong>U88900GJ2026NPL181119</strong>. Fully
            compliant with Gujarat Public Trusts Act, Section 12A, and 80G tax
            exemptions for all donor contributions.
          </p>

          <div class="hq__boxes">
            <div class="hq__box">
              <span class="hq__icon"><i class="fa-solid fa-location-dot"></i></span>
              <p><strong>Morbi Central Secretariat</strong><br>702 Platinum Heights, Somanath Soc. RVP Road, Morbi MDG, Morbi, Gujarat - 363641</p>
            </div>
            <div class="hq__box">
              <span class="hq__icon"><i class="fa-solid fa-phone-volume"></i></span>
              <p><strong>WhatsApp Helpline &amp; Dispatch</strong><br>+91 9137891378<br>24 Hours Active Dispatch Desk</p>
            </div>
          </div>
        </div>

       <form class="form" id="inquiryForm" novalidate>
        <input type="hidden" name="form_action" value="submit_inquiry">
        <input type="hidden" name="csrf_token" value="<?= homeEscape($_SESSION['home_inquiry_csrf_token']) ?>">

        <label for="name">Your Full Name (નામ)</label>
        <input type="text" id="name" name="name" placeholder="e.g. Ramesh Patel" required>

        <label for="phone">Mobile / WhatsApp Number</label>
        <input type="tel" id="phone" name="phone" minlength="10" maxlength="10" placeholder="+91 98XXX XXXXX" required>

        <label for="type">Nature of Inquiry</label>
        <select id="type" name="type" required>
          <option value="Blood Donor Verification">Blood Donor Verification</option>
          <option value="Urgent Blood Request">Urgent Blood Request</option>
          <option value="Volunteer Registration">Volunteer Registration</option>
          <option value="Welfare / Scholarship Help">Welfare / Scholarship Help</option>
          <option value="Other">Other / અન્ય</option>
        </select>

        <label for="message">Message (optional)</label>
        <textarea id="message" name="message" rows="4" maxlength="15000" placeholder="Tell us how we can help."></textarea>

        <button type="submit" class="btn btn--purple btn--block">
          <i class="fa-solid fa-paper-plane"></i> Submit to Morbi Field Coordinator
        </button>

        <p class="form__status" id="formStatus" role="status"></p>
      </form>

      </div>
    </div>
  </section>

</main>

<div class="home-toast" id="homeToast" role="status" aria-live="polite"></div>

<?php include 'footer.php'; ?>

<script src="assets/js/script.js"></script>
<script>
(() => {
  const form = document.getElementById("inquiryForm");
  if (!form) return;

  const status = document.getElementById("formStatus");
  const submitButton = form.querySelector('button[type="submit"]');

  form.addEventListener("submit", async function (event) {
    event.preventDefault();

    if (!form.reportValidity()) return;

    const phone = form.elements.namedItem("phone");
    const digits = phone.value.replace(/\D/g, "");
    if (digits.length < 7 || digits.length > 15) {
      phone.setCustomValidity("Enter a valid phone number.");
      phone.reportValidity();
      phone.setCustomValidity("");
      return;
    }

    submitButton.disabled = true;
    submitButton.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Submitting...';

    try {
      const response = await fetch(window.location.href, {
        method: "POST",
        body: new FormData(form),
        credentials: "same-origin",
        headers: { "X-Requested-With": "XMLHttpRequest" }
      });

      const text = await response.text();

      let result;
      try {
        result = JSON.parse(text);
      } catch {
        console.error("Invalid JSON response:", text);
        throw new Error("The server returned an invalid response.");
      }

      if (!response.ok || !result.ok) {
        throw new Error(result.message || "Could not submit your inquiry.");
      }

      form.reset();
      status.textContent = result.message;
      status.className = "form__status is-success";

      if (typeof showToast === "function") {
        showToast(result.message, "is-success");
      }
    } catch (error) {
      status.textContent = error.message;
      status.className = "form__status is-error";

      if (typeof showToast === "function") {
        showToast(error.message, "is-error");
      }
    } finally {
      submitButton.disabled = false;
      submitButton.innerHTML = '<i class="fa-solid fa-paper-plane"></i> Submit to Morbi Field Coordinator';
    }
  });
})();


</script>



<script>
(function () {
  const hero = document.getElementById('about');
  const card = document.getElementById('portraitCard3D');
  const canvas = document.getElementById('heroParticles');
  if (!hero || !card || !canvas) return;

  const ctx = canvas.getContext('2d');
  let isHovering = false;
  let mouseX = 0, mouseY = 0;
  let targetRx = 0, targetRy = 0, curRx = 0, curRy = 0;

  // 1) Live Morbi Clock Tower Hands
  function updateMorbiClock() {
    const now = new Date();
    const hrAngle = ((now.getHours() % 12) + now.getMinutes() / 60) * 30 - 90;
    const minAngle = now.getMinutes() * 6 - 90;
    const hrEl = document.getElementById('clockHour');
    const minEl = document.getElementById('clockMin');
    if (hrEl) {
      const r = hrAngle * Math.PI / 180;
      hrEl.setAttribute('x2', (260 + Math.cos(r) * 13).toFixed(1));
      hrEl.setAttribute('y2', (168 + Math.sin(r) * 13).toFixed(1));
    }
    if (minEl) {
      const r = minAngle * Math.PI / 180;
      minEl.setAttribute('x2', (260 + Math.cos(r) * 18.5).toFixed(1));
      minEl.setAttribute('y2', (168 + Math.sin(r) * 18.5).toFixed(1));
    }
  }
  updateMorbiClock();
  setInterval(updateMorbiClock, 30000);

  // 2) Smooth Mouse-Driven 3D Tilt
  hero.addEventListener('mousemove', (e) => {
    const rect = hero.getBoundingClientRect();
    mouseX = (e.clientX - rect.left) / rect.width - 0.5;
    mouseY = (e.clientY - rect.top) / rect.height - 0.5;
    targetRy = mouseX * 16;
    targetRx = -mouseY * 12;
    if (!isHovering) {
      isHovering = true;
      card.classList.remove('auto-sway');
    }
  });
  hero.addEventListener('mouseleave', () => {
    isHovering = false;
    mouseX = mouseY = targetRx = targetRy = 0;
    card.style.transform = '';
    card.classList.add('auto-sway');
  });
  (function tiltLoop() {
    if (isHovering) {
      curRx += (targetRx - curRx) * 0.1;
      curRy += (targetRy - curRy) * 0.1;
      card.style.transform = `rotateX(${curRx.toFixed(2)}deg) rotateY(${curRy.toFixed(2)}deg)`;
    }
    requestAnimationFrame(tiltLoop);
  })();

  // 3) Ambient 3D Projected Particle Field
  let W = 0, H = 0;
  function resize() { W = canvas.width = hero.offsetWidth; H = canvas.height = hero.offsetHeight; }
  resize();
  window.addEventListener('resize', resize);

  const palette = ['rgba(147,51,234,', 'rgba(109,40,217,', 'rgba(249,115,22,', 'rgba(251,191,36,'];
  const particles = Array.from({ length: 54 }, (_, i) => ({
    x: (Math.random() - 0.5) * 1400,
    y: (Math.random() - 0.5) * 760,
    z: Math.random() * 900 + 150,
    vy: -(Math.random() * 0.35 + 0.12),
    vz: (Math.random() - 0.5) * 0.4,
    r: Math.random() * 3.4 + 1.4,
    color: palette[i % palette.length],
    phase: Math.random() * Math.PI * 2
  }));

  const FOV = 520;
  (function draw(t) {
    ctx.clearRect(0, 0, W, H);
    const cx = W * 0.56 + mouseX * 38;
    const cy = H * 0.48 + mouseY * 26;
    for (const p of particles) {
      p.y += p.vy;
      p.z += p.vz;
      if (p.y < -420) p.y = 420;
      if (p.z < 140 || p.z > 1050) p.vz *= -1;
      const scale = FOV / (FOV + p.z);
      const sx = cx + p.x * scale;
      const sy = cy + p.y * scale;
      const sr = p.r * scale * 2.2;
      const alpha = Math.min(0.62, scale * 0.9 * (0.55 + 0.45 * Math.sin(t * 0.002 + p.phase)));
      ctx.beginPath();
      ctx.arc(sx, sy, sr, 0, Math.PI * 2);
      ctx.fillStyle = p.color + alpha.toFixed(3) + ')';
      ctx.fill();
      if (sr > 2.8) {
        ctx.beginPath();
        ctx.arc(sx, sy, sr * 2.1, 0, Math.PI * 2);
        ctx.fillStyle = p.color + (alpha * 0.22).toFixed(3) + ')';
        ctx.fill();
      }
    }
    requestAnimationFrame(draw);
  })(0);
})();
</script>
</body>
</html>