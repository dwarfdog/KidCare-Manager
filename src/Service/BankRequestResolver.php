<?php

namespace App\Service;

use App\Entity\BankAccount;
use App\Entity\BankCategory;
use App\Entity\BankTransaction;
use App\Entity\User;
use App\Repository\BankAccountRepository;
use App\Repository\BankCategoryRepository;
use App\Repository\BankTransactionRepository;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Lecture des identifiants et des dates recus par les controleurs Bank.
 * Tout est filtre par utilisateur; un element archive n'est accessible que sur demande explicite de l'appelant.
 */
final class BankRequestResolver
{
    public function __construct(
        private readonly BankAccountRepository $accountRepository,
        private readonly BankCategoryRepository $categoryRepository,
        private readonly BankTransactionRepository $transactionRepository,
    ) {
    }

    public function account(User $user, string $publicId, bool $allowArchived = false): BankAccount
    {
        $account = $this->accountRepository->findOneForUserByPublicId($user, $publicId);
        if (!$account instanceof BankAccount || (!$allowArchived && $account->isArchived())) {
            throw new NotFoundHttpException('Compte introuvable.');
        }

        return $account;
    }

    public function transaction(User $user, string $publicId, bool $allowArchived = false): BankTransaction
    {
        $transaction = $this->transactionRepository->findOneForUserByPublicId($user, $publicId);
        if (!$transaction instanceof BankTransaction || (!$allowArchived && $transaction->isArchived())) {
            throw new NotFoundHttpException('Opération introuvable.');
        }

        return $transaction;
    }

    public function category(User $user, string $publicId, bool $allowArchived = false): BankCategory
    {
        $category = $this->categoryRepository->findOneForUserByPublicId($user, $publicId);
        if (!$category instanceof BankCategory || (!$allowArchived && $category->isArchived())) {
            throw new NotFoundHttpException('Catégorie introuvable.');
        }

        return $category;
    }

    /** Compte actif designe par un parametre d'URL, ou null. */
    public function accountFromQuery(User $user, Request $request, string $name): ?BankAccount
    {
        $value = (string) $request->query->get($name, '');
        $account = $value !== '' ? $this->accountRepository->findOneForUserByPublicId($user, $value) : null;

        return $account !== null && !$account->isArchived() ? $account : null;
    }

    /** Categorie active designee par un parametre d'URL, ou null. */
    public function categoryFromQuery(User $user, Request $request, string $name): ?BankCategory
    {
        $value = (string) $request->query->get($name, '');
        $category = $value !== '' ? $this->categoryRepository->findOneForUserByPublicId($user, $value) : null;

        return $category !== null && !$category->isArchived() ? $category : null;
    }

    public function date(Request $request, string $name, \DateTimeImmutable $default): \DateTimeImmutable
    {
        return $this->nullableDate($request, $name) ?? $default;
    }

    public function nullableDate(Request $request, string $name): ?\DateTimeImmutable
    {
        return self::parseDate((string) $request->query->get($name, ''));
    }

    public static function parseDate(string $value): ?\DateTimeImmutable
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        $errors = \DateTimeImmutable::getLastErrors();

        return $date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0)) ? $date : null;
    }

    /** Montant saisi ou copie d'une page (FrenchNumber::parse); null si la saisie n'est pas un nombre. */
    public static function parseAmount(mixed $value): ?float
    {
        return FrenchNumber::parse($value);
    }

    /**
     * Montant d'un champ facultatif: null s'il est vide.
     *
     * @param string $what nom du champ, en tete du message de refus
     * @param bool   $signed vrai: un montant negatif est accepte
     *
     * @throws \InvalidArgumentException une saisie illisible ou, sauf $signed, negative; le message la montre
     */
    public static function typedAmount(mixed $value, string $what = '', bool $signed = false, bool $percent = false): ?float
    {
        $prefix = $what !== '' ? $what . ' : ' : '';
        try {
            $amount = FrenchNumber::typed($value, $percent);
        } catch (\InvalidArgumentException $refusal) {
            throw new \InvalidArgumentException($prefix . $refusal->getMessage(), 0, $refusal);
        }
        if (!$signed && $amount !== null && $amount < 0) {
            throw new \InvalidArgumentException(sprintf('%sun montant négatif (« %s ») n\'est pas accepté.', $prefix, mb_substr(trim(RequestText::of($value)), 0, 40)));
        }

        return $amount;
    }
}
