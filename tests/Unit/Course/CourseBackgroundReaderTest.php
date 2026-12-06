<?php

namespace App\Tests\Unit\Course;

use App\Service\Course\CourseBackgroundReader;
use PHPUnit\Framework\TestCase;

/** Commande lancee a part sous Linux: sa sortie va dans var/log/courses-work.log. */
final class CourseBackgroundReaderTest extends TestCase
{
    public function testTheOutputGoesToTheLog(): void
    {
        $line = CourseBackgroundReader::detachedCommand(['/usr/bin/php8.4', '/var/www/html/bin/console', 'app:courses:work', '--env=prod', '--no-interaction'], '/var/www/html/var/log/courses-work.log');

        self::assertSame("nohup '/usr/bin/php8.4' '/var/www/html/bin/console' 'app:courses:work' '--env=prod' '--no-interaction' >> '/var/www/html/var/log/courses-work.log' 2>&1 &", $line);
        self::assertStringNotContainsString('/dev/null', $line);
    }

    public function testAnApostropheCannotEndTheArgument(): void
    {
        $line = CourseBackgroundReader::detachedCommand(["l'essai; rm -rf /"], '/tmp/log');

        self::assertSame("nohup 'l'\\''essai; rm -rf /' >> '/tmp/log' 2>&1 &", $line);
    }
}
