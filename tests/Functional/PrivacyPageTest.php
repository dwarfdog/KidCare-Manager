<?php

namespace App\Tests\Functional;

use App\Service\Course\Ai\CourseReceiptLabels;
use App\Service\Course\Ai\CourseReceiptRedactor;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** La page de confidentialite dit ce que l'application fait vraiment: ce qui part, quand, et ce qui est chiffre. */
final class PrivacyPageTest extends WebTestCase
{
    public function testThePageStatesWhatLeavesTheServerAndWhatIsEncrypted(): void
    {
        $page = static::createClient()->request('GET', '/privacy-policy');
        self::assertResponseIsSuccessful();
        $text = $page->filter('main')->text();

        foreach ([
            '25 décembre 2026',
            'pièces jointes bancaires (nom et contenu)',
            'magasins (nom, enseigne, adresse et position), familles, types de produit, articles et codes-barres, photos d\'articles et logos d\'enseignes',
            'le vrai code-barres à Open Food Facts',
            'titre et texte des notifications, clés de synchronisation bancaire',
            'comptes que la banque annonce à cette synchronisation (nom et fin de l\'IBAN) et sa dernière erreur',
            'le nom des fichiers importés et la façon de les lire (séparateur, format des dates, numéros des colonnes)',
            'pour chaque notification son genre, ses dates et l\'adresse de la page qu\'elle ouvre',
            'selon la fonction : nom dans votre catalogue, libellés de ticket avec l\'enseigne et le pays, type de produit et s\'il a été réglé par vous, précision, marque, contenu du paquet et nombre d\'unités, vente à la pièce, au poids ou au volume. Pour ces mêmes fonctions, aussi : code-barres et fiche Open Food Facts de ce code, dernier prix, famille, liste de vos familles d\'articles et de leurs sous-catégories, et liste des types de produit déjà utilisés dans votre catalogue, avec leur unité de comparaison',
            'trop grande ou incomplète non plus. Seul part alors le texte lu, s\'il y en a, et le ticket en indique la raison ; sauf pour une image mal lue, ce texte ne part que si ce serveur y reconnaît un ticket de caisse.',
            'cette relecture est activée au départ',
            'chargées par votre navigateur directement chez Open Food Facts',
            'ne peut plus être repris après une heure',
            'sans les lignes personnelles repérées : nom, adresse et numéro du client ou de l\'adhérent, nom et adresse de livraison ou de facturation ; nom, adresse ou renseignement annoncé par un des mots de la liste ci-dessous',
            'nom devant une cagnotte, numéro de commande annoncé par « Commande », bloc et numéro de la carte bancaire, prénom ou numéro du caissier, numéro de carte ou de compte de fidélité, ligne portant un IBAN, « Merci » suivi d\'un prénom et d\'un nom, adresses e-mail et numéros de téléphone (celui du magasin compris)',
            'une adresse annoncée par le seul mot « Adresse », quand c\'est la première du ticket (elle est prise pour celle du magasin) ; un nom tout en capitales, ou d\'un seul mot, après un des mots de la liste sans deux-points, suivi d\'un nombre en forme de prix sur la même ligne ou seul sur la suivante',
            'jusqu\'au bout de la ligne ou jusqu\'au prix qui la finit, avec l\'adresse écrite dessous. Une date, une heure ou un nombre peut précéder le mot.',
            'Une ligne de plus de 1 000 caractères est masquée en entier.',
            'La liste ci-dessus est la seule protection du texte et de l\'image d\'un ticket : ce qu\'elle n\'annonce pas peut partir chez Anthropic, sans que l\'application vous le demande avant.',
            'Ce que ce serveur n\'a pas pu lire dans une image envoyée part tel quel : un second ticket sur la même photo, un en-tête flou.',
            'une partie de la photo, ou une page, où ce serveur ne reconnaît pas un ticket ne part ni en image ni en texte, ni ses lignes dans une demande suivante. Mais un papier portant des montants (relevé de compte, facture), photographié à côté du ticket, peut partir avec lui.',
            'Une image bien lue, un PDF, un fichier texte, Word ou un tableau où ce serveur ne reconnaît pas un ticket de caisse : rien ne part, ni image, ni texte, ni les lignes lues, et le ticket le dit. Le document est jugé à l\'import, que Claude soit appelé ou non.',
            'au moins 4 mots différents propres aux tickets, en français ou en allemand (total, TVA, caisse, montant…) ; les mots de politesse ne comptent pas. Un relevé de carte, un devis, un bon de livraison ou une lettre de banque qui en contient autant peut être pris pour un ticket et partir. Un vrai ticket mal lu, où il en trouve moins, ne part pas.',
            'tout ce qui est écrit avant ou après le ticket part avec lui, sans les lignes personnelles repérées : une lettre sous le ticket, une note sous le tableau.',
            'où ce serveur repère un nom de personne ou un numéro personnel n\'est pas envoyé, ni à Anthropic, ni à Open Food Facts',
            'Le nom de l\'enseigne indiqué sur la fiche du magasin ; rien pour un magasin sans enseigne.',
            'Une mention écrite à la main n\'est pas repérée. Photographiez un seul ticket à la fois.',
            'Si un rangement complet du catalogue attend son résultat chez Anthropic, l\'application en demande l\'arrêt',
            'sans ce qui suit le « ? »',
            'Son journal des erreurs garde l\'adresse complète',
        ] as $sentence) {
            self::assertStringContainsString($sentence, $text);
        }
        self::assertStringNotContainsString('que vous avez choisi de retirer', $text);
        self::assertStringNotContainsString('Ne sont pas chiffrés : le contenu des pièces jointes', $text);
    }

    /** La page montre toutes les annonces du masquage, et chacune masque ce qui la suit; chaque exemple de limite part. */
    public function testTheAnnouncementsAndTheLimitsOfThePageAreTrue(): void
    {
        $page = static::createClient()->request('GET', '/privacy-policy');
        $redactor = new CourseReceiptRedactor();
        $receipt = "SUPER U\n12 RUE DU COMMERCE\n67500 HAGUENAU\n%s\nPAIN 1,00";
        $listed = CourseReceiptLabels::listed();
        $shown = [];
        $page->filter('#mots-reperes [data-announces]')->each(static function (Crawler $part) use (&$shown): void {
            $shown[] = $part->text();
        });
        $words = explode(', ', implode(', ', $shown));
        self::assertEqualsCanonicalizing(array_merge(...array_values($listed)), $words);
        $escaped = [];
        foreach ($listed as $kind => $labels) {
            $content = ['fact' => '14/03/1981', 'place' => '8 rue des Testovals 67170 TESTOVAL'][$kind] ?? 'Anne TESTOVAL';
            foreach ($labels as $label) {
                $forms = [$label . ' : ' . $content, $label . " :\n" . $content, $label . " :\n\n" . $content, mb_strtoupper($label . ' : ' . $content), $label . ' : ' . $content . ' 12,50'];
                if ($content === 'Anne TESTOVAL') {
                    foreach (['de', 'pour', 'par', 'au nom de', ...in_array($kind, ['greeting', 'salutation'], true) ? [] : ['chez']] as $link) {
                        $forms = [...$forms, $label . ' ' . $link . ' ' . $content, $label . ' ' . $link . "\n" . $content];
                    }
                    $forms = [...$forms, ...$kind === 'weak' ? [] : [$label . ' ' . $content]];
                }
                foreach ($forms as $form) {
                    if (preg_match('/testoval|1981/i', $redactor->clean(sprintf($receipt, $form))) === 1) {
                        $escaped[] = $form;
                    }
                }
            }
        }
        foreach (['Votre dépanneur : Anne TESTOVAL', 'Réparé par Anne TESTOVAL', 'Pour : Anne TESTOVAL', 'c/o Anne TESTOVAL', 'M. TESTOVAL', 'Mme TESTOVAL', 'Herr TESTOVAL', 'Frau TESTOVAL', 'testoval@example.test'] as $form) {
            if (stripos($redactor->clean(sprintf($receipt, $form)), 'testoval') !== false) {
                $escaped[] = $form;
            }
        }
        self::assertSame([], $escaped);
        $limits = self::quoted([(string) preg_replace('/« (?:M\.|Mme|Adresse|Commande|Renseignement personnel|Prénom NOM) »/u', '', implode(' ', $page->filter('[data-limits]')->each(static fn (Crawler $item): string => $item->text())))]);
        self::assertCount(11, $limits);
        foreach ($limits as $form) {
            self::assertStringContainsString($form, $redactor->clean(sprintf($receipt, $form)));
        }
        self::assertStringContainsString("\nSignature de Exemple\n12,50\n", $redactor->clean(sprintf($receipt, "Signature de Exemple\n12,50")));
        self::assertStringNotContainsString('EXEMPLE', $redactor->clean(sprintf($receipt, 'Client : Anne EXEMPLE ' . str_repeat('x', 1000))));
        self::assertStringContainsString("\nANNE EXEMPLE 12,50\n", $redactor->clean(sprintf($receipt, "Client :\nANNE EXEMPLE 12,50")));
        self::assertStringContainsString('Adresse : 3 rue du Moulin', $redactor->clean("SUPER U\nAdresse : 3 rue du Moulin\nPAIN 1,00"));
    }

    /** @return iterable<string, array{string}> */
    public function names(): iterable
    {
        foreach (['Anne TESTOVAL', 'A. TESTOVAL', 'TESTOVAL', 'Anne et Paul TESTOVAL', '12 Anne TESTOVAL', '(Anne TESTOVAL)', 'Anne TESTOVAL 0612345678'] as $name) {
            yield $name => [$name];
        }
    }

    /**
     * Chaque mot de la page, dans chaque disposition qu'elle promet, devant chaque forme de nom et chaque ligne qui peut
     * suivre: le nom ne part pas, et la ligne qui suit reste.
     *
     * @dataProvider names
     */
    public function testEveryAnnouncementHidesEveryShapeOfName(string $name): void
    {
        $page = static::createClient()->request('GET', '/privacy-policy');
        $redactor = new CourseReceiptRedactor();
        $words = [];
        $page->filter('#mots-reperes [data-announces]')->each(static function (Crawler $part) use (&$words): void {
            $words[(string) $part->attr('data-announces')][] = $part->text();
        });
        self::assertSame(['person', 'action', 'place', 'cashier', 'weak', 'greeting', 'fact'], array_keys($words));
        $followers = ['', 'RIZ 1KG 1,90 A', 'CB 12,00', 'TVA 5,5% 0,30', 'PAIN COMPLET 2,10 A'];
        $escaped = $lost = [];
        foreach ($words as $kind => $texts) {
            foreach (explode(', ', implode(', ', $texts)) as $word) {
                $forms = [' : ' . $name, " :\n" . $name, " :\n\n" . $name, " :\n" . $name . "\n8 rue des Testovals\n67170 TESTOVAL", ' : ' . $name . ' 12,50'];
                foreach (['de', 'pour', 'par', 'au nom de', ...$kind === 'greeting' ? [] : ['chez']] as $link) {
                    $forms = [...$forms, ' ' . $link . ' ' . $name, ' ' . $link . "\n" . $name];
                }
                if ($kind !== 'weak' && $kind !== 'greeting') {
                    $forms[] = "\n" . $name;
                }
                if ($kind !== 'weak' && $name === 'Anne TESTOVAL') {
                    $forms[] = ' ' . $name;
                }
                foreach ($forms as $form) {
                    foreach (preg_match('/^ (?:pour|par|au nom de|chez) /', $form) === 1 ? array_slice($followers, 0, 2) : $followers as $follower) {
                        $text = $redactor->clean("SUPER U\n12 RUE DU COMMERCE\n67500 HAGUENAU\n" . $word . $form . "\n" . $follower . "\nLAIT 1,00\nTOTAL 5,00");
                        if (preg_match('/testoval|anne|paul|0612345678/i', $text) === 1) {
                            $escaped[] = $word . $form . ' / ' . $follower;
                        }
                        if (!str_contains($text, $follower . "\nLAIT 1,00\nTOTAL 5,00") || ($kind !== 'fact' && $form === ' : ' . $name . ' 12,50' && !str_contains($text, '12,50'))) {
                            $lost[] = $word . $form . ' / ' . $follower;
                        }
                    }
                }
            }
        }
        self::assertSame([[], 0, [], 0], [array_slice($escaped, 0, 20), count($escaped), array_slice($lost, 0, 20), count($lost)]);
    }

    /**
     * Chaque mot de la page rencontre chaque forme de nom, chaque prefixe (date, heure, nombre) et chaque suite: le nom ne part
     * pas, les articles et le total qui suivent restent. Trois dispositions par texte, a tour de role.
     */
    public function testAnAnnouncementHidesTheNameWhateverSurroundsIt(): void
    {
        $page = static::createClient()->request('GET', '/privacy-policy');
        $redactor = new CourseReceiptRedactor();
        // « Prenom NOM » est reconnu sans deux-points, meme devant un prix; les autres formes ont leurs limites, dites sur la page.
        $full = ['Anne TESTOVAL', 'TESTOVAL Anne', 'Anne-Lise TESTOVAL-DURAND', 'Anne de TESTOVAL', 'Hans von der TESTOVAL', 'N\'Guessan TESTOVAL', 'Anne BOUCHER', 'BOULANGER Anne', 'Anne MARCHAND', 'Anne BERGER', 'Anne CLIENT', 'Anne TESTOVAL & Paul DURAND', 'Mme TESTOVAL', 'M. Paul TESTOVAL'];
        $other = ['ANNÉ TESTOVAL', 'anne testoval', 'SARL TESTOVAL ET FILS', 'Testoval3', 'Anne Boulanger', 'BOUCHER ANNE', 'TESTOVAL', 'Anne T'];
        $names = [...$full, ...$other];
        $before = ['', '02/12/2026 ', '14:32 ', '02/12/2026 14:32 ', '4512 ', 'Le 02/12/2026 à 14h32 - ', '2 décembre 2026 : ', '* ', '#4 '];
        $after = ['', ' 02/12/2026', ' le 02/12/2026', ' à 18h30', ' 18:30', ' 48213377', ' n° 48213377', ' 06 47 11 22 33', ' anne@exemple.test', ' - 48213377', ' (2 colis)', ' [2]', ' 1/2', ', 8 rue des Testovals', ' 67170 TESTOVAL', ' Quai 4', ' Drive', ' prêt', ' M', ' 12,50', ' 12,50 €'];
        $escaped = $lost = [];
        $texts = $turn = 0;
        $page->filter('#mots-reperes [data-announces]')->each(static function (Crawler $part) use ($redactor, $full, $names, $before, $after, &$escaped, &$lost, &$texts, &$turn): void {
            $kind = (string) $part->attr('data-announces');
            foreach (explode(', ', trim($part->text(), ', ')) as $word) {
                ++$turn;
                for ($step = 0; $step < count($after); ++$step) {
                    $name = $names[($step + $turn) % count($names)];
                    $end = $after[($step * 2 + $turn) % count($after)];
                    $start = $before[($step + intdiv($turn, 2)) % count($before)] . $word;
                    $isFull = in_array($name, $full, true);
                    $priced = str_contains($end, '12,50');
                    $forms = [' : ' . $name . $end];
                    foreach ($isFull || !$priced ? ['de', 'pour', 'par', 'au nom de', ...$kind === 'greeting' ? [] : ['chez']] : [] as $link) {
                        $forms = [...$forms, ' ' . $link . ' ' . $name . $end, ' ' . $link . "\n" . $name . $end];
                    }
                    if ($isFull || !$priced) {
                        $forms = [...$forms, " :\n" . $name . $end, ...in_array($kind, ['weak', 'greeting'], true) ? [] : ["\n" . $name . $end]];
                    }
                    if ($isFull && $kind !== 'weak') {
                        $forms[] = ' ' . $name . $end;
                    }
                    foreach (array_unique([$step, $step + 5, $step + 9]) as $choice) {
                        $form = $start . $forms[$choice % count($forms)];
                        $text = $redactor->clean("SUPER U\n12 RUE DU COMMERCE\n67500 HAGUENAU\n" . $form . "\nPAIN COMPLET 2,10 A\nTOTAL 5,00");
                        ++$texts;
                        // Une formule de politesse nomme elle-meme « client » ou « berger »: seul le nom est cherche.
                        if (preg_match('/testoval|(?<!\p{L})ann[eé](?!\p{L})|paul|durand|guessan|hans/iu', $text) === 1) {
                            $escaped[] = $form;
                        }
                        if (!str_contains($text, "\nPAIN COMPLET 2,10 A\nTOTAL 5,00")) {
                            $lost[] = $form;
                        }
                    }
                }
            }
        });
        self::assertGreaterThan(15000, $texts);
        self::assertSame([[], 0, [], 0], [array_slice($escaped, 0, 20), count($escaped), array_slice($lost, 0, 20), count($lost)]);
    }

    /**
     * @param list<string> $texts
     *
     * @return list<string> ce qui est ecrit entre « et »
     */
    private static function quoted(array $texts): array
    {
        preg_match_all('/«\s*(.+?)\s*»/u', implode(' ', $texts), $found);

        return $found[1];
    }
}
