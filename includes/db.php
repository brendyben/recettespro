<?php
/**
 * RecettesPro — accès à la base MySQL/MariaDB.
 *
 * Connexion par variables d'environnement (à définir dans Coolify) :
 *   DB_HOST, DB_PORT (3306 par défaut), DB_NAME, DB_USER, DB_PASS
 *
 * La table `tickets` est créée automatiquement au premier appel.
 */

function rpro_db(): PDO
{
    static $pdo = null;
    if ($pdo !== null) {
        return $pdo;
    }

    $host = getenv('DB_HOST') ?: '127.0.0.1';
    $port = getenv('DB_PORT') ?: '3306';
    $name = getenv('DB_NAME') ?: 'recettespro';
    $user = getenv('DB_USER') ?: 'recettespro';
    $pass = getenv('DB_PASS') ?: '';

    $pdo = new PDO(
        "mysql:host=$host;port=$port;dbname=$name;charset=utf8mb4",
        $user,
        $pass,
        [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
        ]
    );
    $pdo->exec("SET time_zone = '+01:00'"); // Africa/Kinshasa

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS tickets (
            id          INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
            numero      VARCHAR(64)  NOT NULL,
            date_ticket DATE         NOT NULL,
            heure       TIME         NOT NULL,
            agent       VARCHAR(100) NOT NULL,
            commune     VARCHAR(100) NOT NULL,
            marche      VARCHAR(100) NOT NULL,
            montant     INT UNSIGNED NOT NULL,
            type_ticket VARCHAR(50)  NOT NULL DEFAULT '',
            created_at  TIMESTAMP    NOT NULL DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY uq_numero (numero),
            KEY idx_commune_date (commune, date_ticket),
            KEY idx_agent_date (agent, date_ticket)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
    ");

    return $pdo;
}

/**
 * Enregistre un nouveau ticket et renvoie son numéro (AAAAMMJJ-COMMUNE-NNN).
 * Le numéro est calculé dans la base : deux terminaux ne peuvent pas obtenir le même.
 */
function rpro_creer_ticket(string $agent, string $commune, string $marche, int $montant, string $type = ''): array
{
    $pdo    = rpro_db();
    $date   = date('Y-m-d');
    $heure  = date('H:i:s');
    $prefix = date('Ymd') . '-' . strtoupper($commune) . '-';

    for ($essai = 0; $essai < 5; $essai++) {
        $st = $pdo->prepare("
            SELECT COALESCE(MAX(CAST(SUBSTRING(numero, :len) AS UNSIGNED)), 0)
            FROM tickets WHERE numero LIKE :prefix
        ");
        $st->execute([':len' => strlen($prefix) + 1, ':prefix' => $prefix . '%']);
        $numero = $prefix . str_pad((string)($st->fetchColumn() + 1), 3, '0', STR_PAD_LEFT);

        try {
            $ins = $pdo->prepare("
                INSERT INTO tickets (numero, date_ticket, heure, agent, commune, marche, montant, type_ticket)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            ");
            $ins->execute([$numero, $date, $heure, $agent, $commune, trim($marche), $montant, $type]);
            return ['numero' => $numero, 'date' => $date, 'heure' => $heure];
        } catch (PDOException $e) {
            if ($e->errorInfo[1] != 1062) { // 1062 = numéro déjà pris : on recommence
                throw $e;
            }
        }
    }
    throw new RuntimeException("Impossible d'attribuer un numéro de ticket.");
}

/**
 * Tickets au même format que l'ancienne lecture Google Sheets (A:H) :
 * [numero, marche, commune, montant, date, heure, agent, type]
 * pour que les tableaux de bord bourgmestre / gouverneur restent inchangés.
 */
function rpro_tickets_lignes(?string $commune = null): array
{
    $sql = "SELECT numero, marche, commune, montant, date_ticket, heure, agent, type_ticket FROM tickets";
    $params = [];
    if ($commune !== null) {
        $sql .= " WHERE commune = ?";
        $params[] = $commune;
    }
    $sql .= " ORDER BY date_ticket, heure, id";

    $st = rpro_db()->prepare($sql);
    $st->execute($params);
    $rows = [];
    while ($r = $st->fetch()) {
        $rows[] = [
            $r['numero'], $r['marche'], $r['commune'], (string)$r['montant'],
            $r['date_ticket'], substr($r['heure'], 0, 8), $r['agent'], $r['type_ticket'],
        ];
    }
    return $rows;
}

/** Nombre de tickets et total FC d'un agent pour une date. */
function rpro_stats_agent(string $agent, string $date): array
{
    $st = rpro_db()->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(montant), 0) AS total
                              FROM tickets WHERE agent = ? AND date_ticket = ?");
    $st->execute([$agent, $date]);
    $r = $st->fetch();
    return [(int)$r['n'], (int)$r['total']];
}
