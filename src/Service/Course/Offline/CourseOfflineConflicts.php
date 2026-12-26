<?php

namespace App\Service\Course\Offline;

use App\Entity\CourseOfflineConflict;
use App\Entity\User;
use App\Repository\CourseOfflineConflictRepository;
use App\Repository\CourseProductRepository;
use App\Repository\CourseShoppingListRepository;
use App\Service\BankEncryptionService;
use App\Service\Course\CourseProductManager;
use App\Service\Course\CourseProductOrganizer;
use Doctrine\ORM\EntityManagerInterface;

/**
 * L'ecran « Conflits » de Courses: ce que les actions faites sans reseau n'ont pas pu faire seules.
 *
 * Note un conflit (record), les montre (open), applique la valeur retenue (resolve). « Ma valeur » passe par les memes
 * services que l'ecran en ligne (CourseOfflineFields); « la valeur du serveur » ne change rien.
 */
final class CourseOfflineConflicts
{
    public function __construct(
        private readonly CourseOfflineConflictRepository $repository,
        private readonly CourseOfflineFields $fields,
        private readonly CourseProductRepository $products,
        private readonly CourseShoppingListRepository $lists,
        private readonly CourseProductManager $productManager,
        private readonly CourseProductOrganizer $organizer,
        private readonly BankEncryptionService $encryption,
        private readonly EntityManagerInterface $entityManager,
    ) {
    }

    public function count(User $user): int
    {
        return $this->repository->countOpenForUser($user);
    }

    /**
     * @param array<string, mixed> $row     l'action recue (id, op)
     * @param int                  $at      heure de l'action, en millisecondes
     * @param array<string, mixed> $payload champs a enregistrer si « ma valeur » est choisie
     */
    public function record(User $user, string $kind, array $row, int $at, string $targetKind, ?string $targetId, string $label, ?string $field, ?string $mine, ?string $theirs, ?string $message, array $payload): CourseOfflineConflict
    {
        $conflict = (new CourseOfflineConflict())
            ->setUser($user)
            ->setKind($kind)
            ->setOp(is_string($row['op'] ?? null) ? $row['op'] : '')
            ->setActionId(is_string($row['id'] ?? null) ? $row['id'] : '')
            ->setTarget($targetKind, $targetId)
            ->setField($field)
            ->setEncryptedLabel((string) $this->encryption->encrypt(mb_substr($label, 0, 300)))
            ->setEncryptedMine($mine !== null && $mine !== '' ? $this->encryption->encrypt(mb_substr($mine, 0, 2000)) : null)
            ->setEncryptedTheirs($theirs !== null && $theirs !== '' ? $this->encryption->encrypt(mb_substr($theirs, 0, 2000)) : null)
            ->setEncryptedMessage($message !== null && $message !== '' ? $this->encryption->encrypt(mb_substr($message, 0, 2000)) : null)
            ->setEncryptedPayload($payload !== [] ? $this->encryption->encrypt((string) json_encode($payload, JSON_UNESCAPED_UNICODE)) : null)
            ->setMadeAt(\DateTime::createFromImmutable(CourseOfflineReplay::moment($at)));
        $this->entityManager->persist($conflict);

        return $conflict;
    }

    /**
     * Les conflits en attente, prets a afficher.
     *
     * @return list<array{id: string, kind: string, target: string, label: string, setting: ?string, mine: ?string, theirs: ?string, message: ?string, madeAt: \DateTimeInterface, detectedAt: \DateTimeInterface, canMine: bool, mineLabel: ?string, theirsLabel: string, title: string}>
     */
    public function open(User $user): array
    {
        $rows = [];
        foreach ($this->repository->findOpenForUser($user) as $conflict) {
            $kind = $conflict->getKind();
            $target = $conflict->getTargetKind();
            $what = ['product' => 'cet article', 'type' => 'cette fiche', 'list' => 'cette liste'][$target] ?? 'cet élément';
            $canMine = $this->canApplyMine($user, $conflict);
            [$title, $mineLabel, $theirsLabel] = match ($kind) {
                CourseOfflineConflict::KIND_FIELD => ['Le même réglage a été changé sur cet appareil sans réseau et sur le serveur entre-temps. Rien n\'a été écrasé : choisissez la valeur à garder.', 'Garder ma valeur', 'Garder la valeur du serveur'],
                CourseOfflineConflict::KIND_DELETED => ['Vous avez modifié ' . $what . ' sans réseau, mais ' . ($target === 'list' ? 'elle a été archivée' : ($target === 'type' ? 'elle n\'existe plus' : 'il a été supprimé ou archivé')) . ' entre-temps. Rien n\'a été changé.', $canMine ? 'Rétablir l\'article et appliquer ma modification' : null, $canMine ? 'Le laisser archivé (abandonner ma modification)' : 'J\'ai compris'],
                CourseOfflineConflict::KIND_EDITED => ['Vous avez ' . ($target === 'list' ? 'archivé' : 'supprimé') . ' ' . $what . ' sans réseau, mais ' . ($target === 'list' ? 'elle a été modifiée' : 'il a été modifié') . ' entre-temps. Rien n\'a été ' . ($target === 'list' ? 'archivé' : 'supprimé') . '.', $target === 'list' ? 'L\'archiver quand même' : 'Le supprimer quand même', $target === 'list' ? 'La garder' : 'Le garder'],
                CourseOfflineConflict::KIND_NOTICE => [$target === CourseOfflineConflict::TARGET_SHELF ? 'Cette action faite sans réseau a été prise en compte, mais pas pour l\'article ou le magasin où vous l\'aviez faite.' : 'Cette action faite sans réseau a été enregistrée. Une partie de ce qui en dépend dans la Banque n\'a pas suivi.', null, 'J\'ai compris'],
                default => ['Cette action faite sans réseau a été refusée par le serveur : elle n\'a pas été enregistrée.', null, 'J\'ai compris'],
            };
            $rows[] = [
                'id' => $conflict->getPublicId(),
                'kind' => $kind,
                'target' => $target,
                'label' => $this->encryption->decrypt($conflict->getEncryptedLabel()),
                'setting' => $conflict->getField() !== null ? (CourseOfflineFields::LABELS[$conflict->getField()] ?? null) : null,
                'mine' => $conflict->getEncryptedMine() !== null ? $this->encryption->decrypt($conflict->getEncryptedMine()) : null,
                'theirs' => $conflict->getEncryptedTheirs() !== null ? $this->encryption->decrypt($conflict->getEncryptedTheirs()) : null,
                'message' => $conflict->getEncryptedMessage() !== null ? $this->encryption->decrypt($conflict->getEncryptedMessage()) : null,
                'madeAt' => $conflict->getMadeAt(),
                'detectedAt' => $conflict->getDetectedAt(),
                'canMine' => $canMine && $mineLabel !== null,
                'mineLabel' => $canMine ? $mineLabel : null,
                'theirsLabel' => $theirsLabel,
                'title' => $title,
            ];
        }

        return $rows;
    }

    /**
     * Garde, pour l'ecran « Conflits », ce qu'une action enregistree a laisse tel quel dans la Banque.
     *
     * @param array<string, mixed> $row     l'action recue (id, op)
     * @param int                  $at      heure de l'action, en millisecondes
     * @param list<string>         $notices
     */
    public function notice(User $user, array $row, int $at, string $productId, string $label, string $done, array $notices): void
    {
        if ($notices !== []) {
            $this->record($user, CourseOfflineConflict::KIND_NOTICE, $row, $at, CourseOfflineConflict::TARGET_PRODUCT, $productId, $label, null, $done, null, implode(' ', $notices), []);
        }
    }

    /**
     * Applique le choix: MINE (ma valeur, ma suppression), THEIRS ou DISMISSED (rien ne change sur le serveur).
     *
     * @param list<string> $notices recoit ce que « ma valeur » a laisse tel quel dans la Banque
     *
     * @return string|null ce qui empeche d'appliquer « ma valeur » (le conflit reste alors ouvert), ou null
     */
    public function resolve(User $user, CourseOfflineConflict $conflict, string $choice, array &$notices = []): ?string
    {
        if ($conflict->getUser() !== $user || !$conflict->isOpen()) {
            return 'Ce conflit a déjà été réglé.';
        }
        if ($choice !== CourseOfflineConflict::MINE) {
            $conflict->resolve(in_array($conflict->getKind(), CourseOfflineConflict::TO_READ, true) ? CourseOfflineConflict::DISMISSED : CourseOfflineConflict::THEIRS);
            $this->entityManager->flush();

            return null;
        }
        if (!$this->canApplyMine($user, $conflict)) {
            return 'Ce choix n\'est plus possible : ce qui était visé n\'existe plus.';
        }
        // Le choix applique et le conflit regle vont ensemble: sinon le conflit resterait ouvert sur un choix deja
        // fait.
        $connection = $this->entityManager->getConnection();
        $connection->beginTransaction();
        try {
            $error = $this->applyMine($user, $conflict, $notices);
            if ($error === null) {
                $conflict->resolve(CourseOfflineConflict::MINE);
                $this->entityManager->flush();
                $connection->commit();
            } else {
                $connection->rollBack();
            }
        } catch (\Throwable $failure) {
            while ($connection->isTransactionActive()) {
                $connection->rollBack();
            }
            throw $failure;
        }

        return $error;
    }

    private function canApplyMine(User $user, CourseOfflineConflict $conflict): bool
    {
        $id = (string) $conflict->getTargetId();
        $kind = $conflict->getKind();
        if (in_array($kind, CourseOfflineConflict::TO_READ, true) || $id === '') {
            return false;
        }
        if ($conflict->getTargetKind() === CourseOfflineConflict::TARGET_PRODUCT) {
            $product = $this->products->findOneForUserByPublicId($user, $id);

            return $product !== null && ($kind === CourseOfflineConflict::KIND_DELETED ? $product->isArchived() && $conflict->getEncryptedPayload() !== null : !$product->isArchived());
        }
        if ($conflict->getTargetKind() === CourseOfflineConflict::TARGET_TYPE) {
            return $kind === CourseOfflineConflict::KIND_FIELD && $this->fields->typeValues($user, $id) !== null;
        }
        if ($conflict->getTargetKind() === CourseOfflineConflict::TARGET_LIST) {
            $list = $this->lists->findOneForUserByPublicId($user, $id);

            return $list !== null && !$list->isArchived() && $kind !== CourseOfflineConflict::KIND_DELETED;
        }

        return false;
    }

    /** @param list<string> $notices recoit ce qui est reste tel quel dans la Banque */
    private function applyMine(User $user, CourseOfflineConflict $conflict, array &$notices): ?string
    {
        $id = (string) $conflict->getTargetId();
        $kind = $conflict->getKind();
        $payload = $conflict->getEncryptedPayload() !== null ? json_decode($this->encryption->decrypt($conflict->getEncryptedPayload()), true) : [];
        $payload = is_array($payload) ? $payload : [];
        if ($conflict->getTargetKind() === CourseOfflineConflict::TARGET_PRODUCT) {
            $product = $this->products->findOneForUserByPublicId($user, $id);
            if ($product === null) {
                return 'Cet article n\'existe plus.';
            }
            if ($kind === CourseOfflineConflict::KIND_EDITED) {
                $this->productManager->remove($user, $product);
                $this->entityManager->flush();

                return null;
            }
            if ($kind === CourseOfflineConflict::KIND_DELETED) {
                // « Rétablir » et la modification vont ensemble: si elle est refusee, l'article n'est pas retabli a
                // moitie (il resterait retabli sans la modification, et « ma valeur » ne serait plus proposee).
                $connection = $this->entityManager->getConnection();
                $connection->beginTransaction();
                try {
                    $this->organizer->restore($user, $product);
                    $this->entityManager->flush();
                    $error = $this->fields->applyProduct($user, $product, $payload, $notices);
                    if ($error === null) {
                        $connection->commit();

                        return null;
                    }
                    $connection->rollBack();
                } catch (\Throwable $failure) {
                    if ($connection->isTransactionActive()) {
                        $connection->rollBack();
                    }
                    throw $failure;
                }
                // L'etat en memoire de l'article retabli est perime: rien n'en est ecrit ensuite.
                $this->entityManager->clear();

                return $error;
            }

            return $this->fields->applyProduct($user, $product, $payload, $notices);
        }
        if ($conflict->getTargetKind() === CourseOfflineConflict::TARGET_TYPE) {
            $result = $this->fields->applyType($user, $id, $payload);

            return !$result['found'] ? 'Cette fiche n\'existe plus.' : $result['error'];
        }
        $list = $this->lists->findOneForUserByPublicId($user, $id);
        if ($list === null) {
            return 'Cette liste n\'existe plus.';
        }
        if ($kind === CourseOfflineConflict::KIND_EDITED) {
            $list->archive();
        } elseif (is_string($payload['name'] ?? null) && trim($payload['name']) !== '') {
            $list->setName(mb_substr(trim($payload['name']), 0, 120))->touch();
        }
        $this->entityManager->flush();

        return null;
    }
}
