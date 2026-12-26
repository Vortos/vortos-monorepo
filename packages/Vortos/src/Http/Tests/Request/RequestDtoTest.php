<?php

declare(strict_types=1);

namespace Vortos\Http\Tests\Request;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Vortos\Http\Exception\BadRequestException;
use Vortos\Http\Request;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Validation;
use Vortos\Cqrs\Validation\ValidationException;
use Vortos\Cqrs\Validation\VortosValidator;
use Vortos\Http\Request\CastArray;
use Vortos\Http\Request\RequestDto;

final class RegisterUserRequestFixture extends RequestDto
{
    #[Assert\NotBlank]
    #[Assert\Email]
    public string $email = '';

    #[Assert\NotBlank]
    #[Assert\Length(min: 2, max: 100)]
    public string $name = '';

    #[Assert\Positive]
    public int $age = 1;

    public ?string $bio = null;

    public bool $newsletter = false;

    public array $tags = [];
}

enum SizeFixture: string
{
    case Small = 'small';
}

enum RankFixture: int
{
    case First = 1;
}

final class RequiredFieldsFixture extends RequestDto
{
    public function __construct(
        public readonly string $name,
        public readonly array $seats,
        public readonly int $revision = 0,
        public readonly ?string $note = 'none',
        public readonly SizeFixture $size = SizeFixture::Small,
        public readonly RankFixture $rank = RankFixture::First,
        public readonly ?\DateTimeImmutable $on = null,
    ) {}
}

final class SeatFixture extends RequestDto
{
    public function __construct(public readonly int $row, public readonly ?string $note = null) {}
}

final class HallFixture extends RequestDto
{
    public string $title;
    public ?string $motto;

    public function __construct(
        public readonly SeatFixture $best,
        #[CastArray(SeatFixture::class)] public readonly array $seats = [],
        public readonly float $price = 0.0,
    ) {}
}

final class RequestDtoTest extends TestCase
{
    private VortosValidator $validator;

    protected function setUp(): void
    {
        $this->validator = new VortosValidator(
            Validation::createValidatorBuilder()->enableAttributeMapping()->getValidator(),
        );
    }

    private function jsonRequest(array $data, array $query = []): Request
    {
        return Request::create('/test', 'POST', $query, [], [], ['CONTENT_TYPE' => 'application/json'], json_encode($data));
    }

    public function test_hydrates_from_json_body(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'alice@example.com', 'name' => 'Alice', 'age' => 30]),
            $this->validator,
        );
        $this->assertSame('alice@example.com', $dto->email);
        $this->assertSame('Alice', $dto->name);
        $this->assertSame(30, $dto->age);
    }

    public function test_trims_string_inputs(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => '  alice@example.com  ', 'name' => '  Alice  ', 'age' => 30]),
            $this->validator,
        );
        $this->assertSame('alice@example.com', $dto->email);
        $this->assertSame('Alice', $dto->name);
    }

    public function test_unknown_keys_ignored(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'alice@example.com', 'name' => 'Alice', 'age' => 30, 'is_admin' => true, '__proto__' => 'evil']),
            $this->validator,
        );
        $this->assertFalse(isset($dto->is_admin));
    }

    public function test_validation_failure_throws(): void
    {
        $this->expectException(ValidationException::class);
        RegisterUserRequestFixture::fromRequest($this->jsonRequest(['email' => 'bad', 'name' => 'Alice', 'age' => 30]), $this->validator);
    }

    public function test_violation_map_contains_field_paths(): void
    {
        try {
            RegisterUserRequestFixture::fromRequest($this->jsonRequest(['email' => 'bad', 'name' => 'A', 'age' => 30]), $this->validator);
            $this->fail('Expected ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('email', $e->getViolationMap());
        }
    }

    public function test_nullable_field_absent_is_null(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'alice@example.com', 'name' => 'Alice', 'age' => 30]),
            $this->validator,
        );
        $this->assertNull($dto->bio);
    }

    public function test_bool_coercion_string_true(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => 30, 'newsletter' => 'true']),
            $this->validator,
        );
        $this->assertTrue($dto->newsletter);
    }

    public function test_bool_coercion_string_false(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => 30, 'newsletter' => 'false']),
            $this->validator,
        );
        $this->assertFalse($dto->newsletter);
    }

    public function test_bool_coercion_int_1(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => 30, 'newsletter' => 1]),
            $this->validator,
        );
        $this->assertTrue($dto->newsletter);
    }

    public function test_int_coercion_from_string(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => '30']),
            $this->validator,
        );
        $this->assertSame(30, $dto->age);
    }

    public function test_array_coercion_from_json_array(): void
    {
        $dto = RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => 30, 'tags' => ['php', 'ddd']]),
            $this->validator,
        );
        $this->assertSame(['php', 'ddd'], $dto->tags);
    }

    public function test_array_coercion_from_csv_query_string(): void
    {
        $request = Request::create('/test', 'GET', ['email' => 'a@b.com', 'name' => 'Alice', 'age' => '30', 'tags' => 'php,ddd,cqrs']);
        $dto = RegisterUserRequestFixture::fromRequest($request, $this->validator);
        $this->assertSame(['php', 'ddd', 'cqrs'], $dto->tags);
    }

    public function test_invalid_json_throws(): void
    {
        $request = Request::create('/test', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{invalid');
        $this->expectException(BadRequestException::class);
        RegisterUserRequestFixture::fromRequest($request, $this->validator);
    }

    public function test_array_as_string_throws(): void
    {
        $this->expectException(ValidationException::class);
        RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => ['not', 'a', 'string'], 'name' => 'Alice', 'age' => 30]),
            $this->validator,
        );
    }

    public function test_non_numeric_string_as_int_throws(): void
    {
        $this->expectException(ValidationException::class);
        RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => 'Alice', 'age' => 'nope']),
            $this->validator,
        );
    }

    public function test_string_over_65535_throws(): void
    {
        $this->expectException(ValidationException::class);
        RegisterUserRequestFixture::fromRequest(
            $this->jsonRequest(['email' => 'a@b.com', 'name' => str_repeat('a', 65536), 'age' => 30]),
            $this->validator,
        );
    }

    public function test_json_body_overrides_query_string(): void
    {
        $request = Request::create('/test?name=QueryAlice', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'],
            json_encode(['email' => 'a@b.com', 'name' => 'BodyAlice', 'age' => 30]));
        $dto = RegisterUserRequestFixture::fromRequest($request, $this->validator);
        $this->assertSame('BodyAlice', $dto->name);
    }

    public function test_query_string_used_when_no_body(): void
    {
        $request = Request::create('/test', 'GET', ['email' => 'a@b.com', 'name' => 'Alice', 'age' => '30']);
        $dto = RegisterUserRequestFixture::fromRequest($request, $this->validator);
        $this->assertSame('a@b.com', $dto->email);
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function valuesOfTheWrongKind(): iterable
    {
        yield 'null for a required string' => [['name' => null], 'name'];
        yield 'null for a required array' => [['seats' => null], 'seats'];
        yield 'null for one with a default' => [['revision' => null], 'revision'];
        yield 'null for an enum' => [['size' => null], 'size'];
        yield 'a list for an enum' => [['size' => ['small']], 'size'];
        yield 'a word for a number enum' => [['rank' => 'first'], 'rank'];
        yield 'a number for a word enum' => [['size' => 3], 'size'];
        yield 'words for a date' => [['on' => 'next to never'], 'on'];
        yield 'a NUL byte in a string' => [['name' => "Al\0ice"], 'name'];
        yield 'a NUL byte inside a list' => [['seats' => [['row' => "A\0"]]], 'seats'];
        yield 'a NUL byte in a date' => [['on' => "2026-01-01\0"], 'on'];
        yield 'a fraction for a whole number' => [['revision' => 5.5], 'revision'];
        yield 'a fraction in text for a whole number' => [['revision' => '5.5'], 'revision'];
        yield 'a fraction for a number enum' => [['rank' => 1.5], 'rank'];
        yield 'a number too large to be one' => [['revision' => 1e30], 'revision'];
        yield 'digits too many to be a number' => [['revision' => '99999999999999999999'], 'revision'];
    }

    /** @param array<string, mixed> $sent */
    #[DataProvider('valuesOfTheWrongKind')]
    public function test_a_value_of_the_wrong_kind_is_a_violation_of_its_field(array $sent, string $field): void
    {
        try {
            RequiredFieldsFixture::fromRequest($this->jsonRequest($sent + ['name' => 'Alice', 'seats' => ['A1']]), $this->validator);
            $this->fail('It was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame([$field], array_keys($e->getViolationMap()));
        }
    }

    public function test_null_is_kept_where_the_field_allows_it(): void
    {
        $dto = RequiredFieldsFixture::fromRequest($this->jsonRequest(['name' => 'Alice', 'seats' => [], 'note' => null, 'rank' => '1']), $this->validator);

        $this->assertNull($dto->note);
        $this->assertSame(RankFixture::First, $dto->rank);
    }

    /** @param array<string, mixed> $sent @return array<string, string[]> */
    private function refusals(array $sent): array
    {
        try {
            HallFixture::fromRequest($this->jsonRequest($sent), $this->validator);
        } catch (ValidationException $e) {
            return $e->getViolationMap();
        }
        $this->fail('It was accepted.');
    }

    public function test_everything_wrong_is_said_at_once_each_under_its_own_path(): void
    {
        $this->assertSame(
            ['best.row', 'seats[0]', 'seats[1].row', 'seats[2].note', 'price', 'title'],
            array_keys($this->refusals(['best' => ['row' => 'x'], 'seats' => ['A1', [], ['row' => 1, 'note' => []]], 'price' => 'free'])),
        );
        $this->assertSame(['best', 'title'], array_keys($this->refusals([])));
        $this->assertSame(['title'], array_keys($this->refusals(['best' => ['row' => 1]])));
    }

    public function test_a_property_without_a_default_is_null_where_it_may_be(): void
    {
        $dto = HallFixture::fromRequest($this->jsonRequest(['best' => ['row' => 1], 'title' => 'Hall', 'seats' => [['row' => '2']]]), $this->validator);

        $this->assertNull($dto->motto);
        $this->assertSame(2, $dto->seats[0]->row);
    }

    public function test_an_enum_refusal_names_the_choices_and_no_class(): void
    {
        try {
            RequiredFieldsFixture::fromRequest($this->jsonRequest(['name' => 'Alice', 'seats' => [], 'size' => 'huge']), $this->validator);
            $this->fail('It was accepted.');
        } catch (ValidationException $e) {
            $this->assertSame(['size' => ['This value must be one of: small.']], $e->getViolationMap());
        }
    }

    public function test_the_whole_range_of_whole_numbers_is_kept(): void
    {
        foreach ([PHP_INT_MAX, PHP_INT_MIN, (string) PHP_INT_MAX, 0, '-7', ' 12 ', 5.0, '5.0', '1e3'] as $number) {
            $dto = RequiredFieldsFixture::fromRequest($this->jsonRequest(['name' => 'Alice', 'seats' => [], 'revision' => $number]), $this->validator);
            $this->assertSame((int) $number, $dto->revision);
        }
    }
}
