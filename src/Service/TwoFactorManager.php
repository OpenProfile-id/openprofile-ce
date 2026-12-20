<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\User;
use App\Repository\AccountTokenRepository;
use App\Security\TwoFactorSession;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/** All credential mutations/consumption are serialized on the account row. */
final class TwoFactorManager
{
    public function __construct(private readonly EntityManagerInterface $em, private readonly Totp $totp, private readonly TwoFactorSecrets $secrets, private readonly TwoFactorSession $session, private readonly UserPasswordHasherInterface $hasher, private readonly AccountTokenRepository $tokens) {}

    /** @return list<string>|null One-time plaintext recovery codes; never persist them. */
    public function enroll(User $user, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): ?array
    {
        return $this->locked($user, function () use ($user, $secret, $password, $code): ?array {
            if ($user->isTwoFactorEnabled() || !$user->isVerified() || !$this->hasher->isPasswordValid($user, $password)) return null;
            $step = $this->totp->match($secret, $code);
            if ($step === null) return null;
            $recovery = $this->secrets->recoveryCodes($user->getId());
            $user->enableTwoFactor($this->secrets->encrypt($user->getId(), $secret), $recovery['hashes'], $step);
            $this->tokens->invalidateAllFor($user);
            return $recovery['codes'];
        });
    }

    public function verify(User $user, #[\SensitiveParameter] string $code, #[\SensitiveParameter] ?string $password = null): bool
    {
        return $this->locked($user, function () use ($user, $code, $password): bool {
            if ($password !== null && !$this->hasher->isPasswordValid($user, $password)) return false;
            return $this->consume($user, $code);
        }) === true;
    }

    public function disable(User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): bool
    {
        return $this->locked($user, function () use ($user, $password, $code): bool {
            if (in_array('ROLE_ADMIN', $user->getRoles(), true) || !$this->hasher->isPasswordValid($user, $password) || !$this->consume($user, $code)) return false;
            $user->disableTwoFactor();
            $this->tokens->invalidateAllFor($user);
            return true;
        }) === true;
    }

    /** @return list<string>|null */
    public function regenerate(User $user, #[\SensitiveParameter] string $password, #[\SensitiveParameter] string $code): ?array
    {
        return $this->locked($user, function () use ($user, $password, $code): ?array {
            if (!$this->hasher->isPasswordValid($user, $password) || !$this->consume($user, $code)) return null;
            $recovery = $this->secrets->recoveryCodes($user->getId());
            $user->replaceTwoFactorRecoveryHashes($recovery['hashes']);
            $user->invalidateSessions();
            $this->tokens->invalidateAllFor($user);
            return $recovery['codes'];
        });
    }

    private function locked(User $user, callable $operation): mixed
    {
        $binding = $this->session->binding($user);
        return $this->em->wrapInTransaction(function () use ($user, $operation, $binding): mixed {
            // MySQL row lock prevents simultaneous reuse of the same TOTP or recovery code.
            if ($this->em->getConnection()->getDatabasePlatform() instanceof SQLitePlatform) {
                // SQLite has no SELECT FOR UPDATE; take its write lock before reading.
                $this->em->getConnection()->executeStatement('UPDATE app_user SET id = id WHERE id = ?', [$user->getId()]);
                $this->em->refresh($user);
            } else {
                $this->em->refresh($user, LockMode::PESSIMISTIC_WRITE);
            }
            if ($user->isSuspended() || !hash_equals($binding, $this->session->binding($user))) return null;
            return $operation();
        });
    }

    private function consume(User $user, #[\SensitiveParameter] string $code): bool
    {
        if (!$user->isTwoFactorEnabled()) return false;
        $code = trim($code);
        if (preg_match('/\A[0-9]{6}\z/D', $code)) {
            $step = $this->totp->match($this->secrets->decrypt($user->getId(), $user->getTwoFactorSecret()), $code, $user->getTwoFactorLastStep());
            if ($step === null) return false;
            $user->setTwoFactorLastStep($step);
            return true;
        }
        $hash = $this->secrets->recoveryHash($user->getId(), $code);
        if ($hash === null) return false;
        $hashes = $user->getTwoFactorRecoveryHashes();
        foreach ($hashes as $index => $stored) {
            if (hash_equals($stored, $hash)) {
                unset($hashes[$index]);
                $user->replaceTwoFactorRecoveryHashes(array_values($hashes));
                return true;
            }
        }
        return false;
    }
}
