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
use Symfony\Component\Validator\Validator\ValidatorInterface;

#[AsCommand(
    name: 'app:create-user',
    description: 'Create a user'
)]
class CreateUserCommand extends Command
{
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
        $user->setPassword(
            $this->passwordHasher->hashPassword($user, $plainPassword)
        );

        // Same entity rules as the forms (unique e-mail, name length, ...) instead of a database error
        $violations = $this->validator->validate($user);
        if (count($violations) > 0) {
            foreach ($violations as $violation) {
                $output->writeln(sprintf('<error>%s: %s</error>', $violation->getPropertyPath(), $violation->getMessage()));
            }

            return Command::INVALID;
        }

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
