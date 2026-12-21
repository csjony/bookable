<?php

declare(strict_types=1);

namespace App\Security;

use App\Entity\ApiToken;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\AccessToken\AccessTokenHandlerInterface;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;

/** Looks up "Authorization: Bearer bk_…" by its hash. */
final readonly class ApiTokenHandler implements AccessTokenHandlerInterface
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function getUserBadgeFrom(#[\SensitiveParameter] string $accessToken): UserBadge
    {
        $token = $this->em->getRepository(ApiToken::class)->findOneBy(['tokenHash' => ApiToken::hash($accessToken)]);
        if (null === $token) {
            throw new BadCredentialsException('Invalid token.');
        }
        $user = new User($token->getEmail(), $token->isAdmin());

        return new UserBadge($user->getUserIdentifier(), fn () => $user);
    }
}
