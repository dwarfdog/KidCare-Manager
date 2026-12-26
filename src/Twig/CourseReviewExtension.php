<?php

namespace App\Twig;

use App\Entity\CourseProduct;
use App\Service\Course\CourseArticlePicker;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Pour les ecrans qui montrent un article « en clair » (rapprochements proposes): son type, sa marque, sa
 * precision, son contenu, les libelles lus sur les tickets, ses achats et ses derniers prix par enseigne.
 */
final class CourseReviewExtension extends AbstractExtension
{
    public function __construct(
        private readonly CourseArticlePicker $picker,
        private readonly Security $security,
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('course_article_profile', $this->profile(...)),
        ];
    }

    /** @return array<string, mixed>|null null: l'article n'est plus en service */
    public function profile(CourseProduct $product): ?array
    {
        $user = $this->security->getUser();

        return $user instanceof \App\Entity\User ? $this->picker->profile($user, $product) : null;
    }
}
