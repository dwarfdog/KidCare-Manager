<?php

namespace App\Service;

use App\Entity\Nanny;
use App\Entity\User;
use App\Repository\NannyAssignmentRepository;
use App\Repository\NannyRepository;
use App\Service\Course\CourseAttachmentStorage;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Suppression d'un compte et de toutes ses donnees.
 *
 * SQLite tourne sans controle des cles etrangeres (PRAGMA foreign_keys = 0): les « ON DELETE CASCADE »
 * et « SET NULL » declares dans le schema ne s'appliquent donc jamais d'eux-memes.
 * Le compte est efface en suivant le schema lui-meme (cascadeFrom): chaque table qui pointe vers
 * une ligne effacee est traitee selon sa regle (CASCADE: effacee a son tour, SET NULL: lien vide), comme le
 * ferait SQLite avec le controle actif. Une table ajoutee plus tard est donc couverte sans retoucher ce code.
 * Les fichiers des tickets (hors base) et les lots d'import bancaire en attente sont effaces aussi.
 */
final class UserAccountManager
{
    /** Profondeur maximale des cascades (garde-fou contre une boucle dans le schema). */
    private const MAX_DEPTH = 10;

    /** @var array<string, list<array{child: string, column: string, target: string, onDelete: string}>>|null */
    private ?array $references = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly NannyAssignmentRepository $assignmentRepository,
        private readonly NannyRepository $nannyRepository,
        private readonly ActivityLogger $activityLogger,
        private readonly NannyOwnershipService $ownershipService,
        private readonly Connection $connection,
        private readonly CourseAttachmentStorage $attachmentStorage,
        private readonly BankIncomingStore $incomingStore,
    ) {}

    public function deleteAccount(User $user): void
    {
        $username = $user->getUserIdentifier();
        $userId = (int) $user->getId();
        $candidateNannies = [];

        // Fichiers des tickets: notes avant l'effacement des lignes, supprimes une fois la base enregistree.
        $ticketFiles = [];
        foreach ($this->connection->fetchAllAssociative('SELECT public_id, content_hash FROM course_attachment WHERE user_id = ?', [$userId]) as $row) {
            if ((string) $row['content_hash'] !== '') {
                $ticketFiles[] = $this->attachmentStorage->path((string) $row['public_id'], (string) $row['content_hash']);
            }
        }

        $this->entityManager->wrapInTransaction(function () use ($user, $username, $userId, &$candidateNannies): void {
            foreach ($user->getNannyAssignments() as $assignment) {
                if ($assignment->getNanny() instanceof Nanny) {
                    $candidateNannies[$assignment->getNanny()->getPublicId()] = $assignment->getNanny();
                }
                $this->entityManager->remove($assignment);
            }

            foreach ($user->getCareTemplates() as $template) {
                $this->entityManager->remove($template);
            }

            foreach ($user->getCares() as $care) {
                $this->entityManager->remove($care);
            }

            foreach ($user->getMonthlyPayments() as $payment) {
                $this->entityManager->remove($payment);
            }

            foreach ($user->getNannyRates() as $rate) {
                $this->entityManager->remove($rate);
            }

            foreach ($this->nannyRepository->findBy(['createdBy' => $user]) as $nanny) {
                if (!$this->ownershipService->transferBeforeAccountDeletion($nanny, $user)) {
                    $nanny->setCreatedBy(null);
                }
                $candidateNannies[$nanny->getPublicId()] = $nanny;
            }

            $this->activityLogger->record($user, 'account.delete', 'Compte utilisateur supprimé.', ['username' => $username]);
            $this->entityManager->flush();

            // Tout le reste (Banque, Courses, notifications, documents, absences...): selon les regles du schema.
            $this->cascadeFrom('user', '= ?', [$userId], 0);

            foreach ($candidateNannies as $nanny) {
                if ($this->assignmentRepository->countActiveOrHistoricalForNanny($nanny) === 0) {
                    $this->entityManager->remove($nanny);
                }
            }

            $this->entityManager->remove($user);
            $this->entityManager->flush();
        });

        foreach ($ticketFiles as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->incomingStore->discardAllFor($userId);
    }

    /**
     * Applique aux tables qui pointent vers « $table » la regle de leur cle etrangere, pour les lignes de
     * « $table » dont la cle vaut « $match » (fragment SQL avec ses parametres). La ligne de depart n'est
     * pas effacee ici: l'appelant s'en charge (ou la cascade du niveau au-dessus).
     *
     * @param list<int|string> $params
     */
    private function cascadeFrom(string $table, string $match, array $params, int $depth): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new \LogicException(sprintf('Cascade trop profonde depuis la table %s.', $table));
        }

        foreach ($this->references()[$table] ?? [] as $reference) {
            $child = $this->connection->quoteIdentifier($reference['child']);
            $column = $this->connection->quoteIdentifier($reference['column']);
            $parentKeys = $depth === 0
                ? $match
                : sprintf('IN (SELECT %s FROM %s WHERE %s)', $this->connection->quoteIdentifier($reference['target']), $this->connection->quoteIdentifier($table), $match);
            $childMatch = $column . ' ' . $parentKeys;

            if ($reference['onDelete'] === 'CASCADE') {
                if ($reference['child'] === $table) {
                    continue; // cascade d'une table sur elle-meme: les lignes concernees sont deja dans la selection
                }
                $this->cascadeFrom($reference['child'], $childMatch, $params, $depth + 1);
                $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE %s', $child, $childMatch), $params);
            } elseif ($reference['onDelete'] === 'SET NULL') {
                $this->connection->executeStatement(sprintf('UPDATE %s SET %s = NULL WHERE %s', $child, $column, $childMatch), $params);
            }
            // NO ACTION / RESTRICT: rien ici. Pour « user », ces tables (gardes, paiements, tarifs, rattachements,
            // nounous creees) sont traitees plus haut par l'ORM; ailleurs, la ligne enfant est effacee par sa propre
            // cascade depuis « user » (ex. categorie de courses rattachee a une categorie bancaire).
        }
    }

    /** @return array<string, list<array{child: string, column: string, target: string, onDelete: string}>> par table visee */
    private function references(): array
    {
        if ($this->references !== null) {
            return $this->references;
        }

        $references = [];
        $schemaManager = $this->connection->createSchemaManager();
        foreach ($schemaManager->listTableNames() as $tableName) {
            foreach ($schemaManager->listTableForeignKeys($tableName) as $foreignKey) {
                $local = $foreignKey->getLocalColumns();
                $foreign = $foreignKey->getForeignColumns();
                if (count($local) !== 1) {
                    continue;
                }
                $references[strtolower($foreignKey->getForeignTableName())][] = [
                    'child' => $tableName,
                    'column' => $local[0],
                    'target' => $foreign[0] ?? 'id',
                    'onDelete' => strtoupper((string) ($foreignKey->onDelete() ?? 'NO ACTION')),
                ];
            }
        }

        return $this->references = $references;
    }
}
