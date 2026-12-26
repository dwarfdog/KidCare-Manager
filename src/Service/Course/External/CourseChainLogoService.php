<?php

namespace App\Service\Course\External;

use App\Entity\CourseChain;
use App\Entity\CoursePicture;
use App\Entity\User;
use App\Repository\CourseStoreRepository;
use App\Service\Course\Ai\CourseReceiptRedactor;
use App\Service\Course\CourseChainRegistry;
use App\Service\Course\CourseChains;
use App\Service\Course\CoursePictureService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Logo d'une enseigne, cherche sur Wikidata (propriete "logo", P154) puis telecharge depuis Wikimedia Commons et garde
 * reduit dans la base.
 *
 * Seul le nom de l'enseigne part vers ces services: celui ecrit dans « Enseigne » sur un magasin, jamais le nom d'un
 * magasin qui n'en a pas. Un logo est une marque deposee: il n'est copie ici que pour
 * l'affichage prive de l'application.
 */
final class CourseChainLogoService
{
    private const API = 'https://www.wikidata.org/w/api.php';
    private const FILE = 'https://commons.wikimedia.org/wiki/Special:FilePath/';
    private const SERVICE = 'Wikimedia';

    /** Mots qui disent, dans la description Wikidata, qu'il s'agit bien d'une enseigne de magasins. */
    private const SHOPS = '/supermarch|hypermarch|grande distribution|distributeur|magasin|discount|d[ée]tail|drogu|bazar|retail|einzelhandel|handelskette|drogerie|supermarket|grocery/iu';

    /**
     * A defaut: une entreprise, sans plus de precision.
     *
     * Elle ne compte que si elle porte exactement le nom de l'enseigne.
     */
    private const COMPANY = '/enseigne|entreprise|soci[ée]t[ée]|company|unternehmen|coop[ée]rative|cha[iî]ne|commerce/iu';

    /** Attente entre deux enseignes, en microsecondes. */
    private int $pause;

    public function __construct(
        private readonly CourseHttp $http,
        private readonly CoursePictureService $pictures,
        private readonly CourseChainRegistry $registry,
        private readonly EntityManagerInterface $entityManager,
        private readonly CourseStoreRepository $stores,
        private readonly CourseReceiptRedactor $redactor,
        #[Autowire('%kernel.environment%')] string $environment = 'prod',
    ) {
        // Pas d'attente pendant les tests.
        $this->pause = $environment === 'test' ? 0 : 1_200_000;
    }

    /**
     * Cherche le logo des enseignes qui n'en ont pas et n'ont jamais ete cherchees.
     *
     * @return array{found: list<string>, missing: list<string>}
     *
     * @throws CourseExternalException quand Wikimedia ne repond pas
     */
    public function fetchMissing(User $user, bool $retry = false): array
    {
        $found = [];
        $missing = [];
        $asked = 0;
        // La fiche d'une enseigne peut porter le nom d'un magasin sans enseigne: celle-la n'est pas cherchee.
        $declared = [];
        foreach ($this->stores->findActiveForUser($user) as $store) {
            $declared[CourseChains::key($store->getChain())] = true;
        }
        unset($declared['']);
        foreach ($this->registry->sync($user) as $chain) {
            if ($chain->getPictureRef() !== null || (!$retry && $chain->getLogoCheckedAt() !== null)) {
                continue;
            }
            if (!isset($declared[CourseChains::fold($chain->getName())]) || $this->redactor->hidesLabel($chain->getName())) {
                $missing[] = $chain->getName();
                continue;
            }
            // Wikimedia limite le rythme des demandes sans compte: une enseigne par seconde.
            if ($asked++ > 0 && $this->pause > 0) {
                usleep($this->pause);
            }
            if ($this->fetch($user, $chain)) {
                $found[] = $chain->getName();
            } else {
                $missing[] = $chain->getName();
            }
        }

        return ['found' => $found, 'missing' => $missing];
    }

    /**
     * @return bool vrai quand un logo a ete trouve et enregistre
     *
     * @throws CourseExternalException quand Wikimedia ne repond pas
     */
    public function fetch(User $user, CourseChain $chain): bool
    {
        $file = $this->logoFile($chain->getName());
        $chain->markLogoChecked();
        $stored = false;
        if ($file !== null) {
            $url = self::FILE . rawurlencode(str_replace(' ', '_', $file));
            $download = $this->http->getBinary(self::SERVICE, $url, ['width' => 2 * CoursePictureService::LOGO_SIZE]);
            if ($download !== null) {
                try {
                    $picture = $this->pictures->fromBinary($user, $download['body'], CoursePicture::SOURCE_WIKIMEDIA, 'https://commons.wikimedia.org/wiki/File:' . rawurlencode(str_replace(' ', '_', $file)), CoursePictureService::LOGO_SIZE, true);
                    $this->pictures->remove($user, $chain->getPictureRef());
                    $chain->setPictureRef($picture->getPublicId());
                    $stored = true;
                } catch (\InvalidArgumentException) {
                    // Fichier que le serveur ne sait pas lire: l'enseigne reste sans logo.
                }
            }
        }
        $this->entityManager->flush();

        return $stored;
    }

    /** Nom du fichier du logo sur Wikimedia Commons, ou null. */
    private function logoFile(string $chainName): ?string
    {
        $search = $this->http->getJson(self::SERVICE, self::API, ['action' => 'wbsearchentities', 'search' => $chainName, 'language' => 'fr', 'uselang' => 'fr', 'type' => 'item', 'limit' => 8, 'format' => 'json']);
        $candidates = [];
        foreach (is_array($search['search'] ?? null) ? $search['search'] : [] as $hit) {
            if (is_array($hit) && isset($hit['id']) && preg_match('/^Q\d+$/', (string) $hit['id']) === 1) {
                $candidates[(string) $hit['id']] = ['label' => (string) ($hit['label'] ?? ''), 'description' => (string) ($hit['description'] ?? '')];
            }
        }
        if ($candidates === []) {
            return null;
        }
        $entities = $this->http->getJson(self::SERVICE, self::API, ['action' => 'wbgetentities', 'ids' => implode('|', array_keys($candidates)), 'props' => 'claims', 'format' => 'json']);
        $key = CourseChains::fold($chainName);
        // Du plus sur au moins sur: une enseigne de magasins; une entreprise de ce nom exact; une fiche de ce nom
        // exact.
        $ranked = [null, null, null];
        foreach ($candidates as $id => $candidate) {
            $file = $entities['entities'][$id]['claims']['P154'][0]['mainsnak']['datavalue']['value'] ?? null;
            if (!is_string($file) || $file === '') {
                continue;
            }
            $sameName = CourseChains::fold($candidate['label']) === $key;
            if (preg_match(self::SHOPS, $candidate['description']) === 1) {
                $ranked[0] ??= $file;
            } elseif ($sameName && preg_match(self::COMPANY, $candidate['description']) === 1) {
                $ranked[1] ??= $file;
            } elseif ($sameName) {
                $ranked[2] ??= $file;
            }
        }

        return $ranked[0] ?? $ranked[1] ?? $ranked[2];
    }
}
