<?php

namespace App\Service;

/** Choix de rapprochement impossible dans l'apercu d'un releve: rien n'est integre. */
final class BankIncomingChoiceException extends \InvalidArgumentException
{
}
