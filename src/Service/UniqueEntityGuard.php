<?php

namespace App\Service;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Checks the #[UniqueEntity] constraints of an entity before it is flushed, so a duplicate name, key or e-mail address
 * is reported as a business rule (with the message the admin forms show) instead of a failing INSERT, which would also
 * close the entity manager. The unique indexes stay as the last line of defence against concurrent requests.
 */
final readonly class UniqueEntityGuard
{
    public function __construct(
        private ValidatorInterface $validator,
        private EntityManagerInterface $em,
    ) {}

    /**
     * A managed entity whose new values were rejected is reloaded, so a later flush in the same request cannot store
     * them.
     *
     * @param array<string,string> $inputPaths entity field => name of the input field to report, e.g. keyName => key
     *
     * @throws DomainRuleViolation "duplicate" (409)
     */
    public function assertUnique(object $entity, array $inputPaths = []): void
    {
        foreach ($this->validator->validate($entity) as $violation) {
            $constraint = $violation->getConstraint();
            if (!$constraint instanceof UniqueEntity) {
                continue;
            }

            if ($this->em->contains($entity)) {
                $this->em->refresh($entity);
            }

            $path = $violation->getPropertyPath();

            throw new DomainRuleViolation('duplicate', $constraint->message, status: DomainRuleViolation::CONFLICT, propertyPath: $inputPaths[$path] ?? $path, domain: 'validators');
        }
    }
}
