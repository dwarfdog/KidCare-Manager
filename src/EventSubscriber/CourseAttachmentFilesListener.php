<?php

namespace App\EventSubscriber;

use App\Service\Course\CourseAttachmentStorage;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Events;

/**
 * Une fois la base enregistree, les fichiers de tickets remplaces (l'original d'une image allegee) sont
 * supprimes. Pas avant: si l'enregistrement echoue, la base designe encore l'ancien fichier.
 */
#[AsDoctrineListener(event: Events::postFlush)]
final class CourseAttachmentFilesListener
{
    public function __construct(private readonly CourseAttachmentStorage $storage)
    {
    }

    public function postFlush(): void
    {
        $this->storage->purge();
    }
}
