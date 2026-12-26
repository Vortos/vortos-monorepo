<?php

declare(strict_types=1);

namespace Vortos\Http\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vortos\Http\Controller\ErrorController;
use Vortos\Http\Controller\Resolver\BackedEnumValueResolver;
use Vortos\Http\Exception\BadRequestException;
use Vortos\Http\Exception\NotFoundException;
use Vortos\Http\Request;

enum DoorFixture: string
{
    case North = 'north';
}

enum FloorFixture: int
{
    case Ground = 0;
}

/** What a client got wrong is answered as its mistake, in JSON, and never as a fault of the server. */
final class BadRequestResponseTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>}> */
    public static function clientsThatSpeakJson(): iterable
    {
        yield 'plain' => [['CONTENT_TYPE' => 'application/json']];
        yield 'with a charset' => [['CONTENT_TYPE' => 'application/json; charset=utf-8']];
        yield 'accepting it among others' => [['HTTP_ACCEPT' => 'application/json, text/plain, */*']];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('clientsThatSpeakJson')]
    public function test_a_broken_body_is_a_400_in_json(array $headers): void
    {
        $response = (new ErrorController(false, new \Psr\Log\NullLogger()))(
            new BadRequestException('The request body is not valid JSON: Syntax error.'),
            Request::create('/x', 'POST', [], [], [], $headers),
        );

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('The request body is not valid JSON: Syntax error.', json_decode((string) $response->getContent(), true, 512, JSON_THROW_ON_ERROR)['message']);
    }

    public function test_an_address_naming_no_such_case_is_not_found(): void
    {
        $door  = (new \ReflectionFunction(static fn (DoorFixture $door) => null))->getParameters()[0];
        $floor = (new \ReflectionFunction(static fn (FloorFixture $floor) => null))->getParameters()[0];
        $resolver = new BackedEnumValueResolver();
        $request  = static fn (string $name, mixed $raw): Request => new Request([], [], [$name => $raw]);

        self::assertSame(DoorFixture::North, $resolver->resolve($request('door', 'north'), $door));
        self::assertSame(FloorFixture::Ground, $resolver->resolve($request('floor', '0'), $floor));

        foreach ([['door', 'south', $door], ['floor', '9', $floor], ['floor', 'ground', $floor], ['door', [], $door]] as [$name, $raw, $param]) {
            try {
                $resolver->resolve($request($name, $raw), $param);
                self::fail('It was accepted.');
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
