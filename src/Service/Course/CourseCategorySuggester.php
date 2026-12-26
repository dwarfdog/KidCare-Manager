<?php

namespace App\Service\Course;

use App\Entity\CourseCategory;
use App\Entity\CourseReceiptLine;
use App\Entity\User;
use App\Repository\CourseCategoryRepository;
use App\Repository\CourseReceiptLineRepository;
use App\Service\BankEncryptionService;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Propose une categorie pour une ligne de ticket dont le produit n'est pas encore connu. Deux sources,
 * dans cet ordre:
 *  1. les tickets relus et confirmes manuellement: les mots de leurs libelles et la categorie retenue (les corrections
 *     font donc evoluer les propositions);
 *  2. une liste de mots courants, en francais et en allemand, pour les categories fournies par defaut.
 * Ce n'est qu'une proposition, affichee dans l'ecran de relecture et toujours modifiable.
 */
final class CourseCategorySuggester implements ResetInterface
{
    /**
     * Mots courants par categorie par defaut (nom sans accent ni majuscule), en francais et en allemand.
     * L'ordre est significatif: la premiere categorie dont un mot figure dans le libelle l'emporte. Les produits
     * non alimentaires et les produits transformes passent donc avant les fruits et legumes ("jus de
     * pomme" est une boisson, "chausson aux pommes" une patisserie, "savon au lait" de l'hygiene).
     */
    private const KEYWORDS = [
        'bebe' => ['couches', 'pampers', 'huggies', 'drynites', 'babylove', 'lingette', 'lingettes', 'feuchttucher', 'windeln', 'biberon', 'babybrei'],
        'animalerie' => ['chat', 'chats', 'chien', 'chiens', 'croquette', 'croquettes', 'litiere', 'friskies', 'purina', 'whiskas', 'felix', 'catsan', 'cats', 'katze', 'katzen', 'hund', 'hunde', 'knuspermix', 'hygienestreu', 'tierfutter'],
        'hygiene beaute' => ['shampoing', 'shampooing', 'shampoo', 'savon', 'dentifrice', 'deodorant', 'deo', 'schuhdeo', 'douche', 'gel douche', 'rasoir', 'rasoirs', 'coton', 'cotons', 'mouchoirs', 'nivea', 'balea', 'slipeinlagen', 'zahnpasta', 'zahncreme', 'zahnburste', 'seife', 'dusche', 'duschgel', 'kosmetiktucher', 'labello', 'fusspuder', 'fusspilz', 'scholl', 'wattestabchen', 'wattepads', 'taschentucher', 'serviettes', 'tampons', 'creme mains', 'handcreme', 'maquillage', 'mascara', 'vernis', 'parfum', 'brosse'],
        'entretien maison' => ['lessive', 'vaisselle', 'eponge', 'eponges', 'poubelle', 'poubelles', 'essuie', 'sopalin', 'nettoyant', 'javel', 'adoucissant', 'assouplissant', 'vernel', 'lenor', 'softlan', 'calgon', 'somat', 'denkmit', 'mullbeutel', 'spulmittel', 'allzweckreiniger', 'allzweckrein', 'reiniger', 'rohrreiniger', 'waschmittel', 'weichspuler', 'toilettenpapier', 'kuchenrolle', 'papier toilette', 'insecticide', 'raid', 'desodorisant', 'balai', 'besen', 'stubenbesen', 'serpillere', 'aluminium', 'alufolie', 'frischhaltefolie', 'backpapier', 'sacs', 'beutel', 'tabs', 'caps', 'detartrant', 'liquide'],
        'boissons' => ['eau', 'jus', 'nectar', 'soda', 'coca', 'cola', 'pepsi', 'fanta', 'sprite', 'orangina', 'schweppes', 'oasis', 'sirop', 'biere', 'bieres', 'vin', 'champagne', 'cremant', 'cidre', 'cafe', 'dosettes', 'capsules', 'senseo', 'nespresso', 'the', 'tisane', 'infusion', 'limonade', 'monster', 'redbull', 'pulco', 'smoothie', 'sodastream', 'wasser', 'mineralwasser', 'saft', 'apfelsaft', 'orangensaft', 'bier', 'pils', 'wein', 'sekt', 'kaffee', 'tee', 'schorle', 'apfelschorle', 'pfand', 'pfandartikel', 'eistee', 'latte', 'cappuccino'],
        'surgeles' => ['surgele', 'surgeles', 'surgelee', 'surgelees', 'glace', 'glaces', 'sorbet', 'sorbets', 'tiefkuhl', 'tiefkuhlkost', 'eis', 'eiscreme'],
        'epicerie sucree' => ['chocolat', 'chocolats', 'choco', 'choc', 'biscuit', 'biscuits', 'sable', 'sables', 'bonbon', 'bonbons', 'haribo', 'lutti', 'confiture', 'sucre', 'gateau', 'gateaux', 'cake', 'cakes', 'cheesecake', 'cookie', 'cookies', 'cereales', 'muesli', 'kinder bueno', 'kinder schoko', 'kinder surprise', 'kinder country', 'kinder maxi', 'kinder delice', 'kinder pingui', 'kinder riegel', 'kinder joy', 'schokobons', 'bueno', 'milka', 'oreo', 'bounty', 'twix', 'mars', 'snickers', 'nutella', 'nesquik', 'brioche', 'brioches', 'briochettes', 'panna cotta', 'croissant', 'croissants', 'pain au chocolat', 'pains', 'chausson', 'chaussons', 'pitch', 'miel', 'genoises', 'meringue', 'compote', 'compotes', 'tartelette', 'tartelettes', 'tarte', 'galette', 'galettes', 'madeleine', 'madeleines', 'gaufre', 'gaufres', 'crepes', 'biscoff', 'speculoos', 'gifflar', 'vanille', 'caramel', 'praline', 'dessert', 'pate a tartiner', 'schoko', 'schokolade', 'blondschoko', 'zucker', 'rohrzucker', 'puderzucker', 'keks', 'kekse', 'kuchen', 'kaffeekuchen', 'streuselkuchen', 'butterzopf', 'zopf', 'maoam', 'knoppers', 'marzipan', 'gummibarchen', 'lebkuchen', 'stollen', 'honig', 'marmelade', 'konfiture', 'jaffa', 'pretzels', 'kugeln', 'backmischung', 'speisestarke', 'vanillezucker'],
        'epicerie salee' => ['pates', 'pate', 'riz', 'farine', 'huile', 'vinaigre', 'sel fin', 'gros sel', 'epices', 'sauce', 'sauces', 'ketchup', 'mayonnaise', 'moutarde', 'chips', 'crackers', 'monaco', 'aperitif', 'cacahuetes', 'cajou', 'noix', 'amandes', 'pistaches', 'coquillettes', 'fusilli', 'spaghetti', 'penne', 'farfalle', 'tagliatelle', 'conchiglioni', 'lasagne', 'ravioli', 'tortellini', 'gnocchi', 'gnocchis', 'nouilles', 'noodles', 'ramen', 'lentilles', 'haricots', 'pois', 'puree', 'soupe', 'bouillon', 'fond', 'conserve', 'tapas', 'croutons', 'semoule', 'couscous', 'quinoa', 'pizza', 'pizzas', 'quiche', 'burgers', 'burger', 'feuilletee', 'brisee', 'pain', 'baguette', 'toast', 'toasts', 'biscottes', 'snack', 'olives', 'cornichons', 'thon en boite', 'sushi', 'nudeln', 'reis', 'reispapier', 'mehl', 'spatzle', 'knopfle', 'cashewkerne', 'erdnusse', 'mandeln', 'walnusse', 'ol', 'essig', 'salz', 'senf', 'brot', 'brotchen', 'semmelbrosel', 'paniermehl', 'panko', 'suppe', 'bruhe', 'gulasch', 'fix', 'gewurz'],
        'viandes poissons' => ['poulet', 'boeuf', 'porc', 'poitrine', 'veau', 'agneau', 'canard', 'lapin', 'jambon', 'saucisse', 'saucisses', 'saucisson', 'knack', 'knacks', 'lardon', 'lardons', 'bacon', 'saumon', 'colin', 'cabillaud', 'thon', 'crevettes', 'dinde', 'steak', 'steaks', 'viande', 'cervelas', 'chorizo', 'fuet', 'surimi', 'escalope', 'escalopes', 'filet', 'filets', 'cotes', 'saute', 'emince', 'eminces', 'hache', 'merguez', 'bavette', 'rosbif', 'rotisserie', 'charcuterie', 'rillettes', 'boudin', 'hahnchen', 'pollo', 'schinken', 'wurst', 'wurstchen', 'salami', 'lachs', 'fleisch', 'hackfleisch', 'geschnetzeltes', 'geschnetz', 'schnitzel', 'pute', 'rind', 'schwein', 'fisch', 'garnelen', 'speck'],
        'cremerie produits laitiers' => ['lait', 'yaourt', 'yaourts', 'yoplait', 'danone', 'danette', 'danonino', 'fromage', 'fromages', 'beurre', 'margarine', 'emmental', 'mozzarella', 'burrata', 'mascarpone', 'ricotta', 'feta', 'camembert', 'coulommier', 'coulommiers', 'mimolette', 'raclette', 'gouda', 'leerdammer', 'babybel', 'kiri', 'chevre', 'chevres', 'comte', 'brie', 'roquefort', 'parmesan', 'oeuf', 'oeufs', 'creme', 'skyr', 'faisselle', 'joghurt', 'jogh', 'sahnejoghurt', 'kase', 'weichkase', 'frischkase', 'butter', 'sahne', 'kaffeesahne', 'schlagsahne', 'milch', 'quark', 'kinderquark', 'eier', 'schmand'],
        'fruits legumes' => ['pomme', 'pommes', 'banane', 'bananes', 'tomate', 'tomates', 'carotte', 'carottes', 'salade', 'laitue', 'iceberg', 'mache', 'courgette', 'courgettes', 'aubergine', 'oignon', 'oignons', 'poireau', 'poireaux', 'clementine', 'clementines', 'mandarine', 'orange', 'oranges', 'citron', 'citrons', 'poivron', 'poivrons', 'concombre', 'melon', 'pasteque', 'raisin', 'fraise', 'fraises', 'framboise', 'framboises', 'myrtilles', 'avocat', 'champignon', 'champignons', 'radis', 'echalote', 'courge', 'butternut', 'potiron', 'ail', 'poire', 'poires', 'kiwi', 'mangue', 'ananas', 'peche', 'abricot', 'prune', 'cerise', 'chou', 'brocoli', 'epinards', 'endives', 'navet', 'betterave', 'persil', 'basilic', 'kartoffeln', 'apfel', 'aepfel', 'bananen', 'tomaten', 'gurke', 'gurken', 'zwiebel', 'zwiebeln', 'paprika', 'obst', 'gemuse', 'eisbergsalat', 'feldsalat', 'salat', 'clementinen', 'mandarinen', 'orangen', 'zitronen', 'trauben', 'erdbeeren', 'karotten', 'mohren', 'pilze', 'champignons', 'knoblauch', 'birnen', 'zucchini', 'lauch'],
        'vetements' => ['chaussette', 'chaussettes', 'pantalon', 'jean', 'jeans', 'pull', 'veste', 'manteau', 'tshirt', 'shirt', 'pyjama', 'slip', 'culotte', 'collant', 'collants', 'bonnet', 'gants', 'echarpe', 'denim', 'hose', 'pants', 'socken', 'sneakersocken', 'kurzschaftsocke', 'jacke', 'kleid', 'mutze', 'schal', 'handschuhe', 'unterhose', 'schuhe', 'chaussures'],
        'papeterie' => ['stylo', 'stylos', 'feutre', 'feutres', 'surligneur', 'surligneurs', 'cahier', 'cahiers', 'repertoire', 'marqueur', 'marqueurs', 'crayon', 'crayons', 'gomme', 'colle', 'ciseaux', 'classeur', 'enveloppes', 'versandtaschen', 'geschenkpapier', 'papier cadeau', 'scotch', 'agenda', 'guide', 'livre', 'magazine'],
        'jouets loisirs' => ['peluche', 'jouet', 'jouets', 'jeu', 'jeux', 'puzzle', 'ballon', 'basketball', 'lego', 'playmobil', 'poupee', 'figurine', 'spielzeug', 'spiel', 'peppa', 'disney', 'mario', 'pat patrouille'],
        'maison decoration' => ['bougie', 'bougies', 'cadre', 'deco', 'decoration', 'vase', 'coussin', 'sablier', 'guirlande', 'led', 'noel', 'mug', 'mugs', 'assiette', 'assiettes', 'verre', 'verres', 'couverts', 'couteau', 'eplucheur', 'poele', 'casserole', 'boite', 'weihnachten', 'weihn', 'kerze', 'kerzen', 'bitset'],
        'bricolage jardin' => ['pile', 'piles', 'ampoule', 'ampoules', 'vis', 'terreau', 'outil', 'outils', 'tournevis', 'marteau', 'peinture', 'pinceau', 'graines', 'engrais', 'trimmer', 'batterien', 'gluhbirne', 'werkzeug', 'blumenerde'],
        'sport' => ['abdominaux', 'velo', 'halteres', 'fitness', 'yoga', 'running'],
    ];

    /** @var array<int, array{learned: array<string, array<int, int>>, categories: array<int, CourseCategory>, byName: array<string, CourseCategory>}> */
    private array $knowledge = [];

    public function __construct(
        private readonly CourseCategoryRepository $categories,
        private readonly CourseReceiptLineRepository $lines,
        private readonly BankEncryptionService $encryption,
    ) {
    }

    /**
     * L'ouvrier de la file garde les services d'un travail a l'autre, mais pas les entites: rien de lu avant ne sert
     * apres.
     */
    public function reset(): void
    {
        $this->knowledge = [];
    }

    public function suggest(User $user, string $label, string $kind = CourseReceiptLine::KIND_PRODUCT): ?CourseCategory
    {
        if ($kind === CourseReceiptLine::KIND_ADJUSTMENT) {
            return null;
        }
        $knowledge = $this->knowledgeFor($user);
        $words = $this->words($label);

        // 1. Les libelles des tickets deja relus.
        $scores = [];
        foreach ($words as $word) {
            foreach ($knowledge['learned'][$word] ?? [] as $categoryId => $count) {
                $scores[$categoryId] = ($scores[$categoryId] ?? 0) + $count;
            }
        }
        if ($scores !== []) {
            arsort($scores);
            $best = array_key_first($scores);
            // La categorie ne s'impose que si elle domine nettement les autres pour ces mots.
            if ($scores[$best] >= 0.6 * array_sum($scores) && isset($knowledge['categories'][$best])) {
                return $knowledge['categories'][$best];
            }
        }

        // 2. Les mots courants, dans l'ordre des categories; un mot-cle de plusieurs mots ("gel douche")
        // doit figurer tel quel dans le libelle.
        $text = ' ' . implode(' ', $this->words($label, 1)) . ' ';
        foreach (self::KEYWORDS as $categoryName => $keywords) {
            if (!isset($knowledge['byName'][$categoryName])) {
                continue;
            }
            foreach ($keywords as $keyword) {
                // Un mot-cle long se reconnait aussi colle a un autre mot ("KLCToilettenpapier").
                if (str_contains($keyword, ' ') ? str_contains($text, ' ' . $keyword . ' ') : (in_array($keyword, $words, true) || (strlen($keyword) >= 7 && str_contains($text, $keyword)))) {
                    return $knowledge['byName'][$categoryName];
                }
            }
        }

        // Une consigne est celle d'une boisson, quel que soit le mot imprime (« Einwegpfand », « Pfandartikel »).
        return $kind === CourseReceiptLine::KIND_DEPOSIT ? ($knowledge['byName']['boissons'] ?? null) : null;
    }

    /**
     * @return array{learned: array<string, array<int, int>>, categories: array<int, CourseCategory>, byName: array<string, CourseCategory>}
     */
    private function knowledgeFor(User $user): array
    {
        $key = spl_object_id($user);
        if (isset($this->knowledge[$key])) {
            return $this->knowledge[$key];
        }

        $categories = [];
        $byName = [];
        foreach ($this->categories->findActiveForUser($user) as $category) {
            $categories[(int) $category->getId()] = $category;
            $byName[implode(' ', $this->words($category->getName(), 2))] = $category;
        }

        $learned = [];
        foreach ($this->lines->findConfirmedForUser($user) as $line) {
            $category = $line->getCategory();
            if ($category === null || !isset($categories[(int) $category->getId()])) {
                continue;
            }
            // Seuls les tickets relus servent a l'apprentissage: un ticket confirme sans relecture porte les
            // propositions automatiques, et "Autres" n'est qu'un repli.
            if ($line->getReceipt()?->isAutoConfirmed() || $category->isCatchAll()) {
                continue;
            }
            foreach ($this->words($this->encryption->decrypt($line->getEncryptedRawLabel())) as $word) {
                $learned[$word][(int) $category->getId()] = ($learned[$word][(int) $category->getId()] ?? 0) + 1;
            }
        }

        return $this->knowledge[$key] = ['learned' => $learned, 'categories' => $categories, 'byName' => $byName];
    }

    /**
     * Mots d'un libelle, sans accent ni majuscule ni chiffre.
     *
     * @return list<string>
     */
    private function words(string $label, int $minLength = 3): array
    {
        // Minuscules et espaces reduits seulement: la table ci-dessous fait le reste. (La regle des alias,
        // CourseStoreAlias::normalize(), retire aussi la ponctuation: elle ne sert pas ici.)
        $normalized = strtr(mb_strtolower(trim(preg_replace('/\s+/', ' ', $label) ?? '')), [
            'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e', 'à' => 'a', 'â' => 'a', 'ç' => 'c', 'î' => 'i', 'ï' => 'i', 'ô' => 'o', 'û' => 'u', 'ù' => 'u',
            'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'œ' => 'oe',
        ]);
        $words = preg_split('/[^a-z]+/', $normalized) ?: [];

        return array_values(array_unique(array_filter($words, static fn (string $word): bool => strlen($word) >= $minLength)));
    }
}
