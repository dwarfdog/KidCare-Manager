<?php

/**
 * Un processus a part, lance par CourseListWriteLockTest: ouvre une ecriture dans la base, le signale, la garde ouverte le
 * temps donne, puis enregistre (comme un autre appareil dont le geste est en cours).
 *
 * Entree (JSON): path, le fichier de la base; seconds, duree; sql, les ecritures faites.
 *
 *   php tests/Fixtures/hold_base_lock_process.php <fichier cree quand la base est prise>
 */
$task = json_decode((string) stream_get_contents(STDIN), true, 8, JSON_THROW_ON_ERROR);
if (preg_match('~[/\\\\]bdd[/\\\\]~i', $task['path']) === 1) {
    throw new RuntimeException('Base de l\'application refusee.');
}
$base = new PDO('sqlite:' . $task['path'], options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$base->exec('BEGIN IMMEDIATE');
foreach ($task['sql'] as $sql) {
    $base->exec($sql);
}
touch($argv[1]);
usleep((int) ($task['seconds'] * 1_000_000));
$base->exec('COMMIT');
