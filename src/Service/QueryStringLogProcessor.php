<?php

namespace App\Service;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

/**
 * Retire des journaux ce qui suit le « ? » des adresses: une commune cherchee, une position, un texte de recherche s'y
 * liraient en clair. Vaut pour tous les canaux: messages, contexte (dont « request_uri ») et erreurs.
 */
#[AsMonologProcessor]
final class QueryStringLogProcessor
{
    /** Une adresse complete dans un texte, ou une valeur qui commence par « / ». */
    private const QUERY = '~((?:https?://|^/)[^\s"\'<>?]*)\?[^\s"\'<>]*~i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(message: self::clean($record->message), context: array_map(self::value(...), $record->context));
    }

    private static function value(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => self::clean($value),
            is_array($value) => array_map(self::value(...), $value),
            $value instanceof \Throwable => self::error($value),
            default => $value,
        };
    }

    /**
     * Le message d'une erreur ne se change pas. Celle qui porte une telle adresse est redite sans elle; une erreur HTTP
     * garde son genre et son code, d'apres lesquels la production ecarte les pages introuvables.
     *
     * @return \Throwable|array<string, mixed>
     */
    private static function error(\Throwable $error): \Throwable|array
    {
        $told = [];
        $leaks = false;
        for ($cause = $error; $cause !== null; $cause = $cause->getPrevious()) {
            $message = self::clean($cause->getMessage());
            $leaks = $leaks || $message !== $cause->getMessage();
            $told[] = ['class' => $cause::class, 'message' => $message, 'code' => $cause->getCode(), 'file' => $cause->getFile() . ':' . $cause->getLine()];
        }
        if (!$leaks) {
            return $error;
        }

        return $error instanceof HttpExceptionInterface
            ? new HttpException($error->getStatusCode(), $told[0]['message'], null, $error->getHeaders(), (int) $error->getCode())
            : ['error' => $told[0], 'causes' => array_slice($told, 1)];
    }

    private static function clean(string $text): string
    {
        return preg_replace(self::QUERY, '$1', $text) ?? '';
    }
}
