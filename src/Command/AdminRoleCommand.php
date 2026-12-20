<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\AdminAuditEntry;
use App\Repository\AccountTokenRepository;
use App\Repository\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'app:admin:role', description: 'Grant or revoke administration privileges for an existing account.')]
final class AdminRoleCommand extends Command
{
    public function __construct(private readonly UserRepository $users, private readonly AccountTokenRepository $tokens, private readonly EntityManagerInterface $em) { parent::__construct(); }
    protected function configure(): void
    {
        $this->addArgument('email', InputArgument::REQUIRED, 'Existing sign-in email')->addOption('revoke', null, InputOption::VALUE_NONE, 'Remove admin access instead of granting it');
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $user = $this->users->findOneBy(['email' => mb_strtolower(trim((string) $input->getArgument('email')))]);
        if ($user === null) { $io->error('No matching account. Register and confirm its email first.'); return self::FAILURE; }
        $revoke = (bool) $input->getOption('revoke');
        if (!$revoke && (!$user->isVerified() || $user->isSuspended())) { $io->error('Only a confirmed, active account can become an administrator.'); return self::FAILURE; }
        $roles = $user->getRoles();
        if (in_array('ROLE_ADMIN', $roles, true) === !$revoke) { $io->success('No change needed.'); return self::SUCCESS; }
        $roles = array_values(array_filter($roles, static fn(string $role): bool => $role !== 'ROLE_ADMIN' && $role !== 'ROLE_USER'));
        if (!$revoke) $roles[] = 'ROLE_ADMIN';
        $user->setRoles($roles)->invalidateSessions();
        $this->tokens->invalidateAllFor($user);
        $this->em->persist(new AdminAuditEntry(null, $revoke ? 'revoke_admin' : 'grant_admin', 'user', (string) $user->getId()));
        $this->em->flush();
        $io->success($revoke ? 'Admin access revoked.' : 'Admin access granted. Sign in again, then visit /admin.');
        return self::SUCCESS;
    }
}
