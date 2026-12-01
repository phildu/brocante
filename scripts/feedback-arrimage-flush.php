<?php
// Renvoie au hub Arrimage les retours restés en file (hub injoignable au moment de l'envoi).
// Tâche planifiée conseillée : toutes les 10 minutes. `--status` affiche seulement l'état.
if (PHP_SAPI !== 'cli') exit(1);
require __DIR__ . '/../includes/feedback.php';

if (in_array('--status', $argv, true)) {
    $state = feedback_arrimage_status();
    echo 'actif : ' . (feedback_arrimage_active() ? 'oui' : 'non') . ", en file : {$state['queued']}, refusés : {$state['failed']}\n";
    if ($state['last_error'] !== '') echo 'dernière erreur : ' . $state['last_error'] . "\n";
    exit(0);
}
$counts = feedback_arrimage_flush(200);
echo "envoyés : {$counts['sent']}, refusés : {$counts['failed']}, à retenter : {$counts['retry']}\n";
