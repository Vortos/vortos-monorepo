<?php

declare(strict_types=1);

namespace Vortos\Cqrs\Tests\Validation;

use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Argument\ServiceLocatorArgument;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\Constraints\NotBlank;
use Symfony\Component\Validator\ConstraintValidator;
use Symfony\Component\Validator\Validator\ValidatorInterface;
use Vortos\Cqrs\Validation\SymfonyValidatorFactory;

final class SymfonyValidatorFactoryTest extends TestCase
{
    public function test_a_validator_that_is_a_service_gets_what_it_was_given(): void
    {
        $container = new ContainerBuilder();
        $container->register(ForbiddenWordValidator::class, ForbiddenWordValidator::class)
            ->setArgument(0, 'banana')
            ->addTag('vortos.constraint_validator');
        $container->register('validator', ValidatorInterface::class)
            ->setFactory([SymfonyValidatorFactory::class, 'create'])
            ->setArgument(0, new ServiceLocatorArgument(new TaggedIteratorArgument('vortos.constraint_validator', null, null, true)))
            ->setPublic(true);
        $container->compile();

        /** @var ValidatorInterface $validator */
        $validator = $container->get('validator');

        $this->assertCount(1, $validator->validate('banana', new ForbiddenWord()));
        $this->assertCount(0, $validator->validate('apple', new ForbiddenWord()));
        // Built-in constraints are still created as before.
        $this->assertCount(1, $validator->validate('', new NotBlank()));
    }

    public function test_without_services_it_behaves_as_before(): void
    {
        $this->assertCount(1, SymfonyValidatorFactory::create()->validate('', new NotBlank()));
    }
}

final class ForbiddenWord extends Constraint
{
}

final class ForbiddenWordValidator extends ConstraintValidator
{
    public function __construct(private readonly string $word) {}

    public function validate(mixed $value, Constraint $constraint): void
    {
        if ($value === $this->word) {
            $this->context->buildViolation('No.')->addViolation();
        }
    }
}
