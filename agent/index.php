<?php
session_start();
if (!isset($_SESSION['agent'])) {
    header("Location: ../login_agent.php");
    exit;
}
$agentNom     = $_SESSION['agent'];
$agentsMap    = include '../includes/agents.php';
$agentCommune = $agentsMap[$agentNom] ?? '';

// Charger les marchés de la commune
$marches = [];
if (($handle = fopen('../data/marches.csv', 'r')) !== false) {
    fgetcsv($handle);
    while (($data = fgetcsv($handle)) !== false) {
        if (trim($data[0]) === $agentCommune) $marches[] = $data[1];
    }
    fclose($handle);
}

require_once('../includes/db.php');

// Types de tickets et montants
$typeTickets = [
    'Etalage'   => 500,
    'Magasin'   => 2000,
    'Salubrite' => 2000,
    'Securite'  => 2500,
];

$date        = date('Y-m-d');
$heureAffich = date('H:i');
$lastTicket  = '';
$lastData    = null;
$syncStatus  = 'ok'; // ok | error

// Mémoriser le dernier marché utilisé
if (!isset($_SESSION['last_marche']) && !empty($marches)) {
    $_SESSION['last_marche'] = $marches[0];
}
if (isset($_POST['marche'])) {
    $_SESSION['last_marche'] = $_POST['marche'];
}
$selectedMarche = $_SESSION['last_marche'] ?? ($marches[0] ?? '');

// Génération du ticket : enregistré dans MySQL AVANT impression
$dbError = '';
if (isset($_POST['generate'])) {
    $marche     = trim($_POST['marche'] ?? $selectedMarche);
    $typeTicket = $_POST['type_ticket'] ?? '';

    if (!isset($typeTickets[$typeTicket])) {
        $dbError = "Type de ticket inconnu.";
    } else {
        $montant = $typeTickets[$typeTicket]; // montant fixé par le serveur, jamais par le formulaire
        try {
            $t = rpro_creer_ticket($agentNom, $agentCommune, $marche, $montant, $typeTicket);
            $lastTicket = $t['numero'];
            $lastData   = [
                'marche'      => $marche,
                'montant'     => $montant,
                'heure'       => $t['heure'],
                'type_ticket' => $typeTicket,
            ];
        } catch (Throwable $e) {
            error_log('RecettesPro creation ticket : ' . $e->getMessage());
            $dbError = "Ticket NON enregistré (base de données injoignable). Réessayez dans un instant.";
        }
    }
}

// Statistiques du jour (base MySQL)
$countToday = 0;
$totalToday = 0;
try {
    [$countToday, $totalToday] = rpro_stats_agent($agentNom, $date);
} catch (Throwable $e) {
    error_log('RecettesPro stats agent : ' . $e->getMessage());
    if ($dbError === '') $dbError = "Base de données injoignable : les tickets ne peuvent pas être enregistrés.";
}
if ($dbError !== '') $syncStatus = 'error';

// Couleurs par type de ticket
$typeColors = [
    'Etalage'   => ['bg' => '#0d9488', 'light' => '#ccfbf1', 'dark' => '#134e4a'],
    'Magasin'   => ['bg' => '#2563eb', 'light' => '#dbeafe', 'dark' => '#1e3a8a'],
    'Salubrite' => ['bg' => '#d97706', 'light' => '#fef3c7', 'dark' => '#78350f'],
    'Securite'  => ['bg' => '#dc2626', 'light' => '#fee2e2', 'dark' => '#7f1d1d'],
];
?>
<!DOCTYPE html>
<html lang="fr">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1">
  <title>RecettesPro — <?= htmlspecialchars($agentNom) ?></title>
  <link rel="stylesheet" href="../includes/rpro.css">
  <style>
    * { box-sizing: border-box; }

    body {
      background: var(--clr-bg);
      min-height: 100vh;
      margin: 0;
      font-family: var(--font-body);
    }

    /* ── HEADER ── */
    .hbar {
      background: var(--clr-primary);
      color: #fff;
      padding: 0 16px;
      height: 52px;
      display: flex;
      align-items: center;
      justify-content: space-between;
      position: sticky;
      top: 0;
      z-index: 100;
    }
    .hbar-logo {
      font-weight: 800;
      font-size: 1.1rem;
      letter-spacing: -.02em;
    }
    .hbar-logo span { color: var(--clr-accent-lt); }
    .hbar-right {
      display: flex;
      align-items: center;
      gap: 8px;
      font-size: .78rem;
    }
    .commune-pill {
      background: rgba(255,255,255,.15);
      border-radius: 99px;
      padding: 3px 10px;
      font-size: .72rem;
      font-weight: 700;
    }
    .sync-dot {
      width: 8px; height: 8px;
      border-radius: 50%;
      background: #4ade80;
      display: inline-block;
    }
    .sync-dot.error { background: #f87171; }

    /* ── LAYOUT PRINCIPAL ── */
    .main {
      max-width: 520px;
      margin: 0 auto;
      padding: 16px;
      display: flex;
      flex-direction: column;
      gap: 14px;
    }

    /* ── SÉLECTEUR MARCHÉ ── */
    .marche-bar {
      background: white;
      border-radius: 14px;
      padding: 12px 16px;
      display: flex;
      align-items: center;
      gap: 10px;
      box-shadow: 0 1px 4px rgba(0,0,0,.06);
    }
    .marche-bar label {
      font-size: .72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .08em;
      color: var(--clr-text-lt);
      white-space: nowrap;
    }
    .marche-bar select {
      flex: 1;
      border: none;
      background: transparent;
      font-size: .95rem;
      font-weight: 600;
      color: var(--clr-text);
      outline: none;
      cursor: pointer;
    }

    /* ── GRILLE DE BOUTONS ── */
    .tickets-grid {
      display: grid;
      grid-template-columns: 1fr 1fr;
      gap: 12px;
    }
    .ticket-btn {
      border: none;
      border-radius: 16px;
      padding: 20px 16px;
      cursor: pointer;
      display: flex;
      flex-direction: column;
      align-items: flex-start;
      gap: 6px;
      transition: transform .12s, box-shadow .12s;
      box-shadow: 0 2px 8px rgba(0,0,0,.10);
      position: relative;
      overflow: hidden;
      -webkit-tap-highlight-color: transparent;
    }
    .ticket-btn:active {
      transform: scale(.96);
      box-shadow: 0 1px 4px rgba(0,0,0,.10);
    }
    .ticket-btn::after {
      content: '';
      position: absolute;
      inset: 0;
      background: rgba(255,255,255,.08);
      opacity: 0;
      transition: opacity .15s;
    }
    .ticket-btn:active::after { opacity: 1; }

    .ticket-btn .btn-type {
      font-size: .75rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .08em;
      opacity: .85;
    }
    .ticket-btn .btn-montant {
      font-size: 1.55rem;
      font-weight: 800;
      line-height: 1;
      letter-spacing: -.02em;
    }
    .ticket-btn .btn-fc {
      font-size: .78rem;
      font-weight: 600;
      opacity: .75;
    }
    .ticket-btn .btn-icon {
      position: absolute;
      right: 14px;
      top: 50%;
      transform: translateY(-50%);
      font-size: 2rem;
      opacity: .18;
    }

    /* ── STATS DU JOUR ── */
    .stats-bar {
      background: white;
      border-radius: 14px;
      padding: 12px 16px;
      display: flex;
      justify-content: space-between;
      align-items: center;
      box-shadow: 0 1px 4px rgba(0,0,0,.06);
    }
    .stat-item {
      display: flex;
      flex-direction: column;
      align-items: center;
      gap: 2px;
    }
    .stat-val {
      font-size: 1.1rem;
      font-weight: 800;
      color: var(--clr-text);
      font-family: var(--font-mono);
    }
    .stat-label {
      font-size: .65rem;
      font-weight: 600;
      text-transform: uppercase;
      letter-spacing: .06em;
      color: var(--clr-text-lt);
    }
    .stat-divider {
      width: 1px;
      height: 32px;
      background: var(--clr-border);
    }

    /* ── DERNIER TICKET ── */
    .last-ticket {
      background: white;
      border-radius: 14px;
      padding: 14px 16px;
      box-shadow: 0 1px 4px rgba(0,0,0,.06);
    }
    .last-ticket-header {
      display: flex;
      justify-content: space-between;
      align-items: center;
      margin-bottom: 10px;
    }
    .last-ticket-label {
      font-size: .7rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .08em;
      color: var(--clr-text-lt);
    }
    .last-ticket-num {
      font-size: .78rem;
      font-weight: 700;
      font-family: var(--font-mono);
      color: var(--clr-primary);
    }
    .last-ticket-rows {
      display: flex;
      flex-direction: column;
      gap: 4px;
    }
    .ltr {
      display: flex;
      justify-content: space-between;
      font-size: .82rem;
    }
    .ltr-label { color: var(--clr-text-lt); }
    .ltr-val { font-weight: 600; color: var(--clr-text); }
    .last-ticket-amount {
      margin-top: 10px;
      padding-top: 10px;
      border-top: 1px solid var(--clr-border);
      display: flex;
      justify-content: space-between;
      align-items: center;
    }
    .lta-val {
      font-size: 1.4rem;
      font-weight: 800;
      color: var(--clr-primary);
      font-family: var(--font-mono);
    }
    .lta-type {
      font-size: .72rem;
      font-weight: 700;
      text-transform: uppercase;
      letter-spacing: .06em;
      color: var(--clr-text-lt);
    }
    .btn-reimprimer {
      border: 1.5px solid var(--clr-border);
      background: white;
      border-radius: 10px;
      padding: 8px 16px;
      font-size: .8rem;
      font-weight: 700;
      color: var(--clr-text-md);
      cursor: pointer;
      display: flex;
      align-items: center;
      gap: 6px;
      transition: all .15s;
      -webkit-tap-highlight-color: transparent;
    }
    .btn-reimprimer:active {
      background: var(--clr-bg);
      transform: scale(.97);
    }

    /* ── TOAST NOTIFICATION ── */
    .toast {
      position: fixed;
      bottom: 24px;
      left: 50%;
      transform: translateX(-50%) translateY(80px);
      background: #1f2937;
      color: white;
      padding: 10px 20px;
      border-radius: 99px;
      font-size: .85rem;
      font-weight: 600;
      z-index: 999;
      transition: transform .3s cubic-bezier(.34,1.56,.64,1);
      white-space: nowrap;
      pointer-events: none;
    }
    .toast.show { transform: translateX(-50%) translateY(0); }

    /* ── SUNMI BADGE ── */
    .sunmi-badge {
      display: none;
      background: #16a34a;
      color: #fff;
      border-radius: 99px;
      padding: 2px 8px;
      font-size: .62rem;
      font-weight: 700;
    }
    body.sunmi-mode .sunmi-badge { display: inline-block; }

    /* Print target caché */
    #printTarget { display: none; }

    /* Lien vers v1 discret */
    .v1-link {
      text-align: center;
      font-size: .7rem;
      color: var(--clr-text-lt);
      padding-bottom: 8px;
    }
    .v1-link a { color: var(--clr-text-lt); text-decoration: underline; }
  </style>
</head>
<body>

<!-- HEADER -->
<div class="hbar">
  <div class="hbar-logo">R-<span>Pro</span> <span class="sunmi-badge">🖨️ V2s</span></div>
  <div class="hbar-right">
    <span class="commune-pill">👤 <?= htmlspecialchars($agentNom) ?> — <?= htmlspecialchars($agentCommune) ?></span>
    <span class="sync-dot <?= $syncStatus === 'error' ? 'error' : '' ?>" title="<?= $syncStatus === 'ok' ? 'Base de données OK' : 'Base de données injoignable' ?>"></span>
    <a href="logout_agent.php" style="color:rgba(255,255,255,.5);font-size:.75rem;text-decoration:none;">🔒</a>
  </div>
</div>

<!-- MAIN -->
<div class="main">

  <!-- SÉLECTEUR MARCHÉ -->
  <div class="marche-bar">
    <label>🛒 Marché</label>
    <select id="marcheSelect" onchange="updateMarche(this.value)">
      <?php foreach ($marches as $m): ?>
        <option value="<?= htmlspecialchars($m) ?>" <?= $m === $selectedMarche ? 'selected' : '' ?>>
          <?= htmlspecialchars($m) ?>
        </option>
      <?php endforeach; ?>
    </select>
  </div>

  <!-- GRILLE BOUTONS TICKETS -->
  <div class="tickets-grid">
    <?php foreach ($typeTickets as $type => $montant):
      $c = $typeColors[$type] ?? ['bg'=>'#6366f1','light'=>'#e0e7ff','dark'=>'#312e81'];
    ?>
    <form method="post" style="display:contents;">
      <input type="hidden" name="generate" value="1">
      <input type="hidden" name="type_ticket" value="<?= $type ?>">
      <input type="hidden" name="montant" value="<?= $montant ?>">
      <input type="hidden" name="marche" id="marche_<?= $type ?>" value="<?= htmlspecialchars($selectedMarche) ?>">
      <button type="submit"
              class="ticket-btn"
              style="background:<?= $c['bg'] ?>;color:white;"
              onclick="prepareSubmit('<?= $type ?>')">
        <span class="btn-type"><?= $type ?></span>
        <span class="btn-montant"><?= number_format($montant, 0, ',', ' ') ?></span>
        <span class="btn-fc">Francs Congolais</span>
        <span class="btn-icon">🎫</span>
      </button>
    </form>
    <?php endforeach; ?>
  </div>

  <!-- STATS DU JOUR -->
  <div class="stats-bar">
    <div class="stat-item">
      <span class="stat-val"><?= $date ?></span>
      <span class="stat-label">📅 Date</span>
    </div>
    <div class="stat-divider"></div>
    <div class="stat-item">
      <span class="stat-val"><?= $heureAffich ?></span>
      <span class="stat-label">🕐 Heure</span>
    </div>
    <div class="stat-divider"></div>
    <div class="stat-item">
      <span class="stat-val"><?= $countToday ?></span>
      <span class="stat-label">🧾 Tickets</span>
    </div>
    <div class="stat-divider"></div>
    <div class="stat-item">
      <span class="stat-val"><?= number_format($totalToday, 0, ',', ' ') ?></span>
      <span class="stat-label">💰 FC collectés</span>
    </div>
  </div>

  <!-- DERNIER TICKET -->
  <?php if ($lastTicket && $lastData): ?>
  <div class="last-ticket">
    <div class="last-ticket-header">
      <span class="last-ticket-label">🧾 Dernier ticket</span>
      <span class="last-ticket-num"><?= htmlspecialchars($lastTicket) ?></span>
    </div>
    <div class="last-ticket-rows">
      <div class="ltr"><span class="ltr-label">Agent</span><span class="ltr-val"><?= htmlspecialchars($agentNom) ?></span></div>
      <div class="ltr"><span class="ltr-label">Marché</span><span class="ltr-val"><?= htmlspecialchars($lastData['marche']) ?></span></div>
      <div class="ltr"><span class="ltr-label">Heure</span><span class="ltr-val"><?= $lastData['heure'] ?></span></div>
    </div>
    <div class="last-ticket-amount">
      <div>
        <div class="lta-type"><?= htmlspecialchars($lastData['type_ticket']) ?></div>
        <div class="lta-val"><?= number_format($lastData['montant'], 0, ',', ' ') ?> FC</div>
      </div>
      <button class="btn-reimprimer" onclick="reimprimer()">🖨️ Réimprimer</button>
    </div>
  </div>

  <!-- Données cachées pour réimpression -->
  <div id="printTarget"
       data-numero="<?= htmlspecialchars($lastTicket) ?>"
       data-agent="<?= htmlspecialchars($agentNom) ?>"
       data-commune="<?= htmlspecialchars($agentCommune) ?>"
       data-marche="<?= htmlspecialchars($lastData['marche']) ?>"
       data-date="<?= $date ?>"
       data-heure="<?= $lastData['heure'] ?>"
       data-montant="<?= number_format($lastData['montant'], 0, ',', ' ') ?> FC"
       data-type="<?= htmlspecialchars($lastData['type_ticket']) ?>">
    <pre style="font-family:monospace;font-size:12px;line-height:1.7;">
================================
     RECETTES PRO - KINSHASA
================================
Ticket : <?= $lastTicket ?>

Type   : <?= $lastData['type_ticket'] ?>

Agent  : <?= $agentNom ?>

Commune: <?= $agentCommune ?>

Marche : <?= $lastData['marche'] ?>

Date   : <?= $date ?>

Heure  : <?= $lastData['heure'] ?>

--------------------------------
MONTANT: <?= number_format($lastData['montant'], 0, ',', ' ') ?> FC
================================
    </pre>
  </div>
  <?php endif; ?>


</div>

<!-- TOAST -->
<div class="toast" id="toast"></div>

<script>
// Détection Sunmi
(function() {
  try {
    if (window.SunmiPrint && window.SunmiPrint.isAvailable()) {
      document.body.classList.add('sunmi-mode');
    }
  } catch(e) {}
})();

// Mise à jour du marché dans tous les champs cachés
function updateMarche(val) {
  document.querySelectorAll('[id^="marche_"]').forEach(function(el) {
    el.value = val;
  });
}

// Prépare le submit : met à jour le marché avant envoi
function prepareSubmit(type) {
  var sel = document.getElementById('marcheSelect');
  if (sel) {
    var field = document.getElementById('marche_' + type);
    if (field) field.value = sel.value;
  }
}

// Toast notification
function showToast(msg) {
  var t = document.getElementById('toast');
  t.textContent = msg;
  t.classList.add('show');
  setTimeout(function() { t.classList.remove('show'); }, 2500);
}

// Impression du dernier ticket
function reimprimer() {
  var target = document.getElementById('printTarget');
  if (!target) { showToast('Aucun ticket à réimprimer'); return; }
  imprimerTicket(target);
}

// Impression via Sunmi ou navigateur
function imprimerTicket(target) {
  if (window.SunmiPrint
      && typeof window.SunmiPrint.isAvailable === 'function'
      && window.SunmiPrint.isAvailable()) {

    var ticket = {
      titre:   "RECETTESPRO - VILLE DE KINSHASA",
      numero:  target.dataset.numero  || "",
      agent:   target.dataset.agent   || "",
      commune: target.dataset.commune || "",
      marche:  target.dataset.marche  || "",
      date:    target.dataset.date    || "",
      heure:   target.dataset.heure   || "",
      montant: target.dataset.montant || "",
      libelle: (target.dataset.type || "Montant collecte")
    };

    try {
      var result = window.SunmiPrint.printTicket(JSON.stringify(ticket));
      if (result === "OK") {
        showToast("✅ Ticket imprimé !");
      } else {
        showToast("❌ Erreur : " + result);
        printViaNavigateur(target);
      }
    } catch(err) {
      printViaNavigateur(target);
    }
    return;
  }
  printViaNavigateur(target);
}

function printViaNavigateur(target) {
  var w = window.open('', '_blank', 'width=340,height=480');
  w.document.write(target.innerHTML);
  w.document.close();
  w.focus();
  w.print();
  w.close();
}

<?php if ($dbError !== ''): ?>
window.addEventListener('load', function() { alert(<?= json_encode($dbError, JSON_UNESCAPED_UNICODE) ?>); });
<?php endif; ?>

// Auto-impression après génération d'un ticket
<?php if ($lastTicket && $lastData): ?>
window.addEventListener('load', function() {
  var target = document.getElementById('printTarget');
  if (target) {
    setTimeout(function() { imprimerTicket(target); }, 400);
  }
});
<?php endif; ?>
</script>
</body>
</html>
