<?php

namespace App\Command;

use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\PasswordHasher\PasswordHasherInterface;
use Symfony\Component\Validator\Constraints\Choice;
use Symfony\Component\Validator\Constraints\Length;
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(
    name: 'app:create-user',
    description: 'Create a user'
)]
class CreateUserCommand extends Command
{
    private const array ROLES = ['ROLE_USER', 'ROLE_ADMIN'];

    public function __construct(
        private EntityManagerInterface $entityManager,
        private UserPasswordHasherInterface $passwordHasher,
        private ValidatorInterface $validator,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED)
            ->addArgument('password', InputArgument::REQUIRED)
            ->addArgument('role', InputArgument::OPTIONAL, 'User role', 'ROLE_USER')
            ->addOption('name', null, InputOption::VALUE_REQUIRED, 'Display name (required to save the profile later)', '');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $email = (string) $input->getArgument('email');
        $plainPassword = (string) $input->getArgument('password');
        $role = (string) $input->getArgument('role');

        $user = new User();
        $user->setEmail($email);
        $user->setName(trim((string) $input->getOption('name')));
        $user->setRoles([$role]);

        // Validate before hashing (the hasher throws for passwords over 4096 bytes): the entity rules (e-mail,
        // uniqueness, name length) plus what the admin form checks on top, role and password
        $errors = [];
        foreach ($this->validator->validate($user) as $violation) {
            $errors[] = sprintf('%s: %s', $violation->getPropertyPath(), $violation->getMessage());
        }
        foreach ($this->validator->validate($role, new Choice(choices: self::ROLES)) as $violation) {
            $errors[] = sprintf('role: %s (%s)', $violation->getMessage(), implode(', ', self::ROLES));
        }
        // Minimum as in the admin form (characters), maximum as the hasher counts it (bytes)
        $passwordRules = [new Length(min: 8), new Length(max: PasswordHasherInterface::MAX_PASSWORD_LENGTH, countUnit: Length::COUNT_BYTES)];
        foreach ($this->validator->validate($plainPassword, $passwordRules) as $violation) {
            $errors[] = sprintf('password: %s', $violation->getMessage());
        }

        if ($errors !== []) {
            foreach ($errors as $error) {
                $output->writeln(sprintf('<error>%s</error>', $error));
            }

            return Command::INVALID;
        }

        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));
        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $output->writeln(sprintf(
            'User "%s" created with role %s',
            $email,
            $role
        ));

        return Command::SUCCESS;
    }
}
