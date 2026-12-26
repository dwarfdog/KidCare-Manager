<?php

namespace App\EventSubscriber;

use App\Service\Course\CourseReceiptWrite;
use App\Service\FrenchNumber;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Twig\Environment;

/**
 * Formulaires de plus de champs que PHP n'en lit (max_input_vars, 1000 par defaut): au-dela, PHP ignore la fin de
 * l'envoi.
 *
 * Le script de la page (assets/lib/form_pack.js) regroupe les champs d'un grand formulaire en un seul; ils sont remis a
 * leur place ici, avant toute action, comme PHP les aurait lus. Seuls les champs sont remplis: ni fichier, ni attribut,
 * ni en-tete, et les controles de la page (jeton compris) s'appliquent ensuite comme a tout envoi.
 *
 * Un envoi non regroupe et coupe par PHP n'est jamais traite. Il se reconnait au nombre de champs du texte recu, ou a sa
 * marque de fin absente (START et END, premier et dernier champ des formulaires qui grandissent avec les donnees).
 * L'action qui sait reafficher sa saisie (CourseReceiptWrite::$keepsForm) la recoit en entier avec le message, les
 * autres repondent par une page qui dit que rien n'est enregistre.
 *
 * Taille maximale: MOST champs, soit 2000 lignes de ticket de quinze champs et 200 champs pour le reste de la page
 * (magasin, total, paiements), et post_max_size.
 */
final class WholeFormSubscriber implements EventSubscriberInterface
{
    /** Champ qui porte tous les autres: liste JSON de paires [nom, valeur]. */
    public const PACKED = '_packed';

    /** Premier et dernier champ d'un formulaire long. */
    public const START = '_form_start';
    public const END = '_form_end';

    /** Attributs de la requete: nombre de champs envoyes, quand PHP n'a pas tout lu; vrai si tous sont remis en place. */
    public const CUT = '_form_cut';
    private const RESTORED = '_form_restored';

    /** Nombre de champs acceptes dans un envoi. */
    private const MOST = 30200;

    /** Octets acceptes dans le champ qui porte les autres: plus de 130 par champ. */
    private const HEAVIEST = 4_194_304;

    /**
     * Bornes d'un nom de champ: crochets (« a[b][c] » en compte deux) et chiffres d'une cle entiere. Des noms tres
     * profonds epuisent la memoire; de tres grandes cles, choisies pour se ranger au meme endroit, le processeur.
     */
    private const DEEPEST = 8;
    private const LONGEST_NUMBER = 9;

    private readonly int $limit;

    public function __construct(private readonly Environment $twig, private readonly TokenStorageInterface $tokens, ?int $limit = null)
    {
        $this->limit = $limit ?? (int) ini_get('max_input_vars');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            // Apres la connexion (priorite 8): seul un compte connecte fait remettre des champs en place.
            KernelEvents::REQUEST => ['onRequest', 7],
            // Apres les verrous d'ecriture (CourseReceiptWriteSubscriber, BankOperationsWriteSubscriber).
            KernelEvents::CONTROLLER => ['onController', -10],
        ];
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest() || !$request->isMethod('POST')) {
            return;
        }
        if (!self::isUrlEncoded($request) && !str_starts_with(self::contentType($request), 'multipart/form-data')) {
            return;
        }
        // Visiteur, ou session finie pendant la saisie: rien n'est remis en place, et la page repond comme a tout envoi
        // (connexion demandee).
        if ($this->tokens->getToken()?->getUser() === null) {
            return;
        }
        $packed = $request->request->all()[self::PACKED] ?? null;
        if ($packed !== null) {
            // Mesure avant la lecture: un crochet au moins par champ, et ceux des noms et des textes.
            if (!is_string($packed) || strlen($packed) > self::HEAVIEST || substr_count($packed, '[') + substr_count($packed, '{') > 10 * self::MOST) {
                throw self::unreadable();
            }
            $pairs = json_decode($packed, true, 4);
            if (!is_array($pairs) || !array_is_list($pairs)) {
                throw self::unreadable();
            }
            $request->request->remove(self::PACKED);
            if (count($pairs) > self::MOST) {
                $request->attributes->set(self::CUT, count($pairs));

                return;
            }
            $request->request->replace(self::fields($pairs, $request->request->all()));
        } elseif (($sent = $this->cut($request)) > 0) {
            $request->attributes->set(self::CUT, $sent);
            if ($sent <= self::MOST && self::isUrlEncoded($request) && $request->getContent() !== '') {
                $request->request->replace(self::fields(self::pairs($request), []));
                $request->attributes->set(self::RESTORED, true);
            }
        }
        $request->request->remove(self::START);
        $request->request->remove(self::END);
    }

    public function onController(ControllerEvent $event): void
    {
        $request = $event->getRequest();
        $sent = $request->attributes->get(self::CUT);
        if (!is_int($sent) || !$event->isMainRequest()) {
            return;
        }
        $write = $event->getAttributes(CourseReceiptWrite::class)[0] ?? null;
        if ($write instanceof CourseReceiptWrite && $write->keepsForm && $request->attributes->getBoolean(self::RESTORED)) {
            $request->attributes->set(CourseReceiptWrite::BUSY, sprintf(
                'Rien n\'a été enregistré : le script de la page ne s\'est pas chargé, et elle a envoyé %s champs, plus que le serveur n\'en lit en une fois (%s). Rechargez la page, en acceptant de renvoyer le formulaire : votre saisie s\'affiche de nouveau ci-dessous, et vous pourrez l\'enregistrer.',
                FrenchNumber::decimal($sent, 0),
                FrenchNumber::decimal($this->limit, 0),
            ));

            return;
        }
        $limit = $sent > self::MOST ? self::MOST : $this->limit;
        $event->setController(fn (): Response => new Response(
            $this->twig->render('components/form_cut.html.twig', ['sent' => $sent, 'limit' => $limit, 'scripted' => $sent > self::MOST]),
            Response::HTTP_REQUEST_ENTITY_TOO_LARGE,
        ));
    }

    private static function unreadable(): BadRequestHttpException
    {
        return new BadRequestHttpException('Champs regroupés illisibles.');
    }

    /** Nombre de champs envoyes si PHP en a ignore, sinon 0. */
    private function cut(Request $request): int
    {
        $fields = $request->request->all();
        $read = 0;
        array_walk_recursive($fields, static function () use (&$read): void { ++$read; });
        // Marque de debut sans marque de fin: la suite n'est pas arrivee.
        $open = isset($fields[self::START]) && !isset($fields[self::END]);
        if (self::isUrlEncoded($request)) {
            $content = $request->getContent();
            $sent = $content === '' ? 0 : substr_count($content, '&') + 1;

            return $open || ($this->limit > 0 && $sent > $this->limit) ? max($sent, $read) : 0;
        }

        // Envoi avec fichiers: son texte brut n'est plus lisible; PHP s'arrete exactement a la limite.
        return $open || ($this->limit > 0 && $read >= $this->limit) ? $read : 0;
    }

    private static function contentType(Request $request): string
    {
        return strtolower((string) $request->headers->get('CONTENT_TYPE'));
    }

    /** @return list<array{string, string}> champs du texte recu, dans l'ordre */
    private static function pairs(Request $request): array
    {
        $pairs = [];
        foreach (explode('&', $request->getContent()) as $field) {
            [$name, $value] = explode('=', $field, 2) + [1 => ''];
            $pairs[] = [urldecode($name), urldecode($value)];
        }

        return $pairs;
    }

    private static function isUrlEncoded(Request $request): bool
    {
        return str_starts_with(self::contentType($request), 'application/x-www-form-urlencoded');
    }

    /**
     * Range des paires [nom, valeur] comme PHP le fait des champs d'un formulaire (« lignes[3][prix] », « ids[] »).
     *
     * @param array<mixed>         $pairs
     * @param array<string, mixed> $fields champs deja lus
     *
     * @return array<string, mixed>
     */
    private static function fields(array $pairs, array $fields): array
    {
        foreach ($pairs as $pair) {
            if (!is_array($pair) || !is_string($pair[0] ?? null) || !is_string($pair[1] ?? null)) {
                continue;
            }
            // Memes regles que PHP: espaces de tete ignores, « . » et espace remplaces par « _ » avant le premier crochet,
            // crochet jamais referme remplace aussi, texte apres le dernier crochet ferme ignore.
            if (preg_match('/^ *([^\[]+)((?:\[[^\]]*\])*)(\[?)/s', $pair[0], $name) !== 1) {
                continue;
            }
            $first = strtr($name[1], '. ', '__');
            if ($name[2] === '' && $name[3] !== '') {
                $first .= '_' . strtr(substr($pair[0], strlen($name[0])), '. ', '__');
            }
            preg_match_all('/\[([^\]]*)\]/s', $name[2], $keys);
            if (count($keys[1]) > self::DEEPEST) {
                throw self::unreadable();
            }
            $place = &$fields[$first];
            foreach ($keys[1] as $key) {
                if (strlen($key) > self::LONGEST_NUMBER && preg_match('/^-?\d+$/', $key) === 1) {
                    throw self::unreadable();
                }
                if (!is_array($place)) {
                    $place = [];
                }
                if (trim($key, " \t\r\n") === '') {
                    $place[] = null;
                    $key = array_key_last($place);
                }
                $place = &$place[$key];
            }
            $place = $pair[1];
            unset($place);
        }

        return $fields;
    }
}
