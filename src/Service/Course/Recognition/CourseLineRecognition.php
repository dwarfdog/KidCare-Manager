<?php

namespace App\Service\Course\Recognition;

use App\Entity\CourseStore;
use App\Entity\User;
use App\Model\CourseLineProposal;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Reunit les propositions de toutes les sources (App\Service\Course\Recognition\CourseLineRecognizerInterface) pour les
 * lignes d'un ticket.
 *
 * Une source qui echoue ne fait pas perdre les propositions des autres.
 */
final class CourseLineRecognition
{
    /** @param iterable<CourseLineRecognizerInterface> $recognizers */
    public function __construct(
        #[AutowireIterator('app.course_line_recognizer')]
        private readonly iterable $recognizers,
    ) {
    }

    /**
     * @param array<int, array{label: string, barcode: ?string, quantity: ?float, unit: ?string, unitPrice: ?float}> $lines lignes de produit, par rang
     * @param string|null                                                                                            $chain enseigne lue sur le ticket, quand le magasin n'est pas encore connu
     *
     * @return array<int, list<CourseLineProposal>> propositions par rang de ligne: les articles d'abord (du plus sur au
     *     moins sur), puis le reste
     */
    public function proposals(User $user, ?CourseStore $store, ?string $chain, array $lines): array
    {
        $known = array_fill_keys(array_keys($lines), []);
        if ($lines === []) {
            return $known;
        }
        $request = new CourseRecognitionRequest($store, $chain, $lines);
        foreach ($this->recognizers as $recognizer) {
            try {
                $found = $recognizer->recognize($user, $request->withKnown($known));
            } catch (\Throwable) {
                // Une source en panne (service exterieur, budget epuise): les autres propositions restent.
                continue;
            }
            foreach ($found as $index => $proposals) {
                if (!array_key_exists($index, $known)) {
                    continue;
                }
                foreach ($proposals as $proposal) {
                    if ($proposal instanceof CourseLineProposal) {
                        $known[$index][] = $proposal;
                    }
                }
            }
        }

        return $known;
    }
}
