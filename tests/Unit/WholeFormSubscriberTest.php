<?php

namespace App\Tests\Unit;

use App\EventSubscriber\WholeFormSubscriber;
use App\Service\Course\CourseReceiptWrite;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/** Formulaires de plus de champs que PHP n'en lit: regroupes, ils passent entiers; coupes, ils sont refuses. */
final class WholeFormSubscriberTest extends TestCase
{
    public function testPackedFieldsTakeTheirPlaceBack(): void
    {
        $request = $this->post(['_token' => 'jeton', '_packed' => json_encode([['lines[0][label]', 'Lait & œufs'], ['lines[12][label]', 'Pain'], ['ids[]', '4'], ['ids[]', '5'], ['totalToPay', '12,50']])]);
        $this->read($request, 10);
        self::assertSame(['_token' => 'jeton', 'lines' => [0 => ['label' => 'Lait & œufs'], 12 => ['label' => 'Pain']], 'ids' => ['4', '5'], 'totalToPay' => '12,50'], $request->request->all());
    }

    /** @dataProvider trickyForms */
    public function testPackedFieldsAreReadAsPhpReadsThem(array $pairs): void
    {
        $query = implode('&', array_map(static fn (array $pair): string => urlencode($pair[0]) . '=' . urlencode($pair[1]), $pairs));
        parse_str($query, $expected);
        $packed = $this->post(['_packed' => json_encode($pairs)]);
        $this->read($packed, 1000);
        self::assertSame($expected, $packed->request->all());

        // Meme lecture quand le texte recu est relu apres une coupure.
        $cut = $this->post([], $query);
        $this->read($cut, count($pairs) - 1);
        self::assertSame($expected, $cut->request->all());
    }

    /** @return iterable<string, array{list<array{string, string}>}> */
    public static function trickyForms(): iterable
    {
        yield 'listes' => [[['a[]', '1'], ['a[]', '2'], ['a[b][]', 'x'], ['a[b][]', ''], ['a[7]', 'sept'], ['a[]', 'huit']]];
        yield 'cles' => [[['a[0][x]', '0'], ['a[0][y]', ''], ['a[08][x]', '8'], ['a[-1]', '-1'], ['a[1.5]', 'v'], ['a[b.c d]', 'e']]];
        yield 'doublons' => [[['nom', 'un'], ['nom', 'deux'], ['a', 'texte'], ['a[b]', 'liste'], ['a[b][c]', 'plus bas'], ['c[]', '1'], ['c', 'fin']]];
        yield 'textes' => [[['x', '0'], ['vide', ''], ['é[œ]', '« Pâté » & 50 % = +1'], ['ligne', "un\r\ndeux"], ['b[cle]', '[]{}"\\']]];
        yield 'noms' => [[['a.b c', '1'], [' tete', '2'], ['a[b', '3'], ['a[b]c', '4'], ['d[ e]', '5'], ['d[ ]', '6'], ['f[g][h', '7']]];
    }

    public function testAMissingLastFieldRefusesTheForm(): void
    {
        foreach (['application/x-www-form-urlencoded', 'multipart/form-data; boundary=x'] as $type) {
            $request = $this->post(['_form_start' => '1', 'ids' => ['4']], '_form_start=1&ids[]=4');
            $request->headers->set('CONTENT_TYPE', $type);
            $subscriber = $this->read($request, 1000);
            $event = $this->controller($request, static fn (): Response => new Response('enregistre'));
            $subscriber->onController($event);
            self::assertSame(413, ($event->getController())()->getStatusCode());
        }
        $whole = $this->post(['_form_start' => '1', 'ids' => ['4'], '_form_end' => '1'], '_form_start=1&ids[]=4&_form_end=1');
        $this->read($whole, 1000);
        self::assertSame(['ids' => ['4']], $whole->request->all());
        self::assertFalse($whole->attributes->has(WholeFormSubscriber::CUT));
    }

    public function testOnlyFieldsOfAFormAreFilled(): void
    {
        $packed = json_encode([['_controller', 'x'], ['HTTP_HOST', 'x'], ['ticket', 'x']]);
        $request = $this->post(['_packed' => $packed]);
        $before = [$request->server->all(), $request->attributes->all(), $request->files->all(), $request->query->all(), $request->cookies->all()];
        $this->read($request, 1000);
        self::assertSame($before, [$request->server->all(), $request->attributes->all(), $request->files->all(), $request->query->all(), $request->cookies->all()]);

        $json = $this->post(['_packed' => $packed]);
        $json->headers->set('CONTENT_TYPE', 'application/json');
        $this->read($json, 1000);
        self::assertSame(['_packed' => $packed], $json->request->all());
    }

    /** @dataProvider unreadable */
    public function testAnUnreadablePackIsRefused(mixed $packed): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->read($this->post(['_packed' => $packed]), 1000);
    }

    /** @return iterable<string, array{mixed}> */
    public static function unreadable(): iterable
    {
        yield 'pas du JSON' => ['[["a"'];
        yield 'objet' => ['{"a":"b"}'];
        yield 'liste' => [['a']];
        // Refuse avant la lecture: des millions de champs vides epuiseraient la memoire.
        yield 'trop de champs a lire' => ['[' . str_repeat('["",""],', 302000) . '["",""]]'];
        yield 'trop d\'objets a lire' => ['[' . str_repeat('{"a":1},', 302001) . '1]'];
        yield 'trop lourd' => ['[' . str_repeat('"a",', 1100000) . '"a"]'];
        yield 'nom de neuf niveaux' => [json_encode([['a' . str_repeat('[]', 9), '1']])];
        yield 'cles choisies pour la lenteur' => [json_encode([['a[9223372036854775807]', '1'], ['a[]', '2']])];
        yield 'JSON trop profond' => ['[[["a",["b",["c"]]]]]'];
    }

    public function testAVisitorNeverHasFieldsPutBack(): void
    {
        $cut = $this->post(['a' => '1'], 'a=1&b=2&c=3');
        $this->read($cut, 2, false);
        self::assertSame(['a' => '1'], $cut->request->all());
        self::assertFalse($cut->attributes->has(WholeFormSubscriber::CUT));
        $packed = $this->post(['_packed' => '[["a","1"]]']);
        $this->read($packed, 1000, false);
        self::assertSame(['_packed' => '[["a","1"]]'], $packed->request->all());
    }

    public function testTheLastAcceptedFieldIsRead(): void
    {
        $request = $this->post(['_packed' => json_encode(array_fill(0, 30200, ['a[]', '']))]);
        $this->read($request, 1000);
        self::assertCount(30200, $request->request->all()['a']);
        self::assertFalse($request->attributes->has(WholeFormSubscriber::CUT));
    }

    public function testTooManyFieldsAreRefused(): void
    {
        $request = $this->post(['_packed' => json_encode(array_fill(0, 30201, ['a[]', '']))]);
        $subscriber = $this->read($request, 1000);
        $event = $this->controller($request, static fn (): Response => new Response('enregistre'));
        $subscriber->onController($event);
        self::assertSame('30201/30200', ($event->getController())()->getContent());
    }

    public function testACutFormIsRefusedAndNothingTypedIsLost(): void
    {
        $fields = ['lines' => array_fill(0, 12, ['label' => 'Pain']), 'totalToPay' => '12,50'];
        $request = $this->post(['lines' => array_slice($fields['lines'], 0, 10)], http_build_query($fields));
        $subscriber = $this->read($request, 10);
        self::assertSame($fields, $request->request->all());

        $event = $this->controller($request, [new class {
            #[CourseReceiptWrite(keepsForm: true)]
            public function save(): Response
            {
                return new Response('page');
            }
        }, 'save']);
        $subscriber->onController($event);
        $message = (string) $request->attributes->get(CourseReceiptWrite::BUSY);
        self::assertStringContainsString('le script de la page ne s\'est pas chargé, et elle a envoyé 13 champs', $message);
        self::assertStringContainsString('Rechargez la page, en acceptant de renvoyer le formulaire', $message);

        $event = $this->controller($request, static fn (): Response => new Response('enregistre'));
        $subscriber->onController($event);
        $answer = ($event->getController())();
        self::assertSame(413, $answer->getStatusCode());
        self::assertSame('13/10', $answer->getContent());
    }

    public function testAFormWithinTheLimitGoesThrough(): void
    {
        $request = $this->post(['a' => '1'], 'a=1');
        $subscriber = $this->read($request, 10);
        $event = $this->controller($request, static fn (): Response => new Response('enregistre'));
        $subscriber->onController($event);
        self::assertSame('enregistre', ($event->getController())()->getContent());
    }

    /** @param array<string, mixed> $fields */
    private function post(array $fields, string $content = ''): Request
    {
        return Request::create('/', 'POST', $fields, [], [], ['CONTENT_TYPE' => 'application/x-www-form-urlencoded'], $content);
    }

    private function read(Request $request, int $limit, bool $signedIn = true): WholeFormSubscriber
    {
        $tokens = new TokenStorage();
        if ($signedIn) {
            $tokens->setToken(new UsernamePasswordToken(new InMemoryUser('essai', null), 'main'));
        }
        $subscriber = new WholeFormSubscriber(new Environment(new ArrayLoader(['components/form_cut.html.twig' => '{{ sent }}/{{ limit }}'])), $tokens, $limit);
        $subscriber->onRequest(new RequestEvent($this->createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST));

        return $subscriber;
    }

    private function controller(Request $request, callable $controller): ControllerEvent
    {
        return new ControllerEvent($this->createStub(HttpKernelInterface::class), $controller, $request, HttpKernelInterface::MAIN_REQUEST);
    }
}
