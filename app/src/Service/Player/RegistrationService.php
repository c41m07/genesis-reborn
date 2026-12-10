<?php
namespace App\Service\Player;
use App\Entity\Player;
use App\Entity\RegistrationTermsAcceptance;
use App\Manager\GameManager;
use App\Repository\GameRepository;
use App\Validator\DTO\RegistrationData;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
final class RegistrationService
{
    public function __construct(private GameManager $manager,private GameRepository $repo,private UserPasswordHasherInterface $hasher) {}
    public function register(RegistrationData $data, bool $starterEligible = false, ?string $acceptedTermsVersion = null): Player
    {
        $email=mb_strtolower(trim($data->email));$username=trim($data->username);
        if($this->repo->one(Player::class,['email'=>$email]) || $this->repo->one(Player::class,['username'=>$username])) throw new \DomainException('Cette adresse email ou ce pseudo est déjà utilisé.');
        $p=new Player();$p->email=$email;$p->username=$username;$p->password=$this->hasher->hashPassword($p,$data->plainPassword);
        $p->firstPlanetStarterPending = $starterEligible;
        $this->manager->transaction(function () use ($p, $acceptedTermsVersion): void {
            $this->manager->save($p);
            if ($acceptedTermsVersion !== null) {
                $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
                $this->manager->save(new RegistrationTermsAcceptance($p, $acceptedTermsVersion, $now));
            }
        });

        return $p;
    }
}
