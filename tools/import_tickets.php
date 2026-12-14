<?php
/**
 * Import de tickets existants dans la base MySQL (ligne de commande uniquement).
 *
 *   php tools/import_tickets.php fichier1.csv [fichier2.csv ...]
 *
 * Formats acceptés (détectés ligne par ligne) :
 *   - tampon de l'application (tickets_buffer.csv) :
 *       date, heure, agent, commune, marche, montant, numero[, type]
 *   - export CSV du Google Sheet (onglet Sheet1) :
 *       numero, marche, commune, montant, date, heure, agent[, type]
 * Les tickets déjà présents (même numéro) sont ignorés : on peut relancer sans risque.
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
date_default_timezone_set('Africa/Kinshasa');
require __DIR__ . '/../includes/db.php';

if ($argc < 2) {
    fwrite(STDERR, "Usage : php tools/import_tickets.php fichier.csv [...]\n");
    exit(1);
}

$pdo = rpro_db();
$ins = $pdo->prepare("
    INSERT IGNORE INTO tickets (numero, date_ticket, heure, agent, commune, marche, montant, type_ticket)
    VALUES (?, ?, ?, ?, ?, ?, ?, ?)
");
$isDate = fn($v) => (bool)preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$v));

foreach (array_slice($argv, 1) as $file) {
    if (!is_readable($file)) {
        fwrite(STDERR, "Introuvable : $file\n");
        continue;
    }
    $lus = $ajoutes = $ignores = 0;
    $fh = fopen($file, 'r');
    while (($c = fgetcsv($fh)) !== false) {
        if (count($c) < 7) continue;
        $c = array_map('trim', $c);
        if ($isDate($c[0])) {                 // format tampon
            [$date, $heure, $agent, $commune, $marche, $montant, $numero] = $c;
        } elseif ($isDate($c[4])) {           // format Google Sheet
            [$numero, $marche, $commune, $montant, $date, $heure, $agent] = $c;
        } else {
            continue;                         // en-tête ou ligne illisible
        }
        $type = $c[7] ?? '';
        $lus++;
        $ins->execute([$numero, $date, $heure, $agent, $commune, $marche, (int)$montant, $type]);
        $ins->rowCount() ? $ajoutes++ : $ignores++;
    }
    fclose($fh);
    echo "$file : $lus lus, $ajoutes ajoutés, $ignores déjà présents\n";
}
