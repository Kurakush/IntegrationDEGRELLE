<?php

namespace App\Command;

use App\Entity\Event;
use App\Entity\Registration;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Ticket 1 : démontre la gestion de la concurrence sur la jauge.
 * N utilisateurs différents envoient POST /api/registrations EN MÊME TEMPS (curl_multi)
 * sur le même événement. Attendu : exactement « capacité » inscrits, jamais plus.
 *
 *   docker compose exec api php bin/console app:race          # 20 requêtes sur « Atelier réparation vélo » (3 places)
 *   docker compose exec api php bin/console app:race 50 --event=2
 */
#[AsCommand(name: 'app:race', description: 'Lance N inscriptions simultanées sur un événement pour tester la jauge')]
final class RaceCommand
{
    private const PASSWORD = 'password';

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument(description: 'Nombre de requêtes simultanées')] int $requests = 20,
        #[Option(description: 'Id de l\'événement (par défaut : « Atelier réparation vélo »)')] ?int $event = null,
        #[Option(description: 'URL de l\'API vue depuis le conteneur')] string $url = 'http://localhost:8000',
    ): int {
        $target = null !== $event
            ? $this->em->find(Event::class, $event)
            : $this->em->getRepository(Event::class)->findOneBy(['title' => 'Atelier réparation vélo']);
        if (!$target instanceof Event) {
            $io->error('Événement introuvable.');

            return Command::FAILURE;
        }

        // 1. On repart de zéro : plus aucune inscription sur cet événement
        $this->em->createQuery('DELETE FROM '.Registration::class.' r WHERE r.event = :event')
            ->setParameter('event', $target)
            ->execute();

        // 2. N utilisateurs de test (race01@eventflow.test, race02@...) : créés une seule fois
        $emails = [];
        for ($i = 1; $i <= $requests; ++$i) {
            $email = \sprintf('race%02d@eventflow.test', $i);
            if (null === $this->em->getRepository(User::class)->findOneBy(['email' => $email])) {
                $user = new User($email);
                $user->setPassword($this->hasher->hashPassword($user, self::PASSWORD));
                $this->em->persist($user);
            }
            $emails[] = $email;
        }
        $this->em->flush();

        // 3. Un token JWT par utilisateur (connexions une par une : ce n'est pas ce qu'on teste)
        $io->text(\sprintf('Connexion de %d utilisateurs...', $requests));
        $tokens = [];
        foreach ($emails as $email) {
            [$status, $body] = $this->post($url.'/api/login', ['email' => $email, 'password' => self::PASSWORD]);
            if (200 !== $status) {
                $io->error("Connexion impossible pour $email (HTTP $status). L'API tourne-t-elle sur $url ?");

                return Command::FAILURE;
            }
            $tokens[] = json_decode($body, true)['token'];
        }

        // 4. Toutes les inscriptions partent EN MÊME TEMPS
        $io->text(\sprintf('Envoi de %d inscriptions simultanées sur « %s » (%d places)...', $requests, $target->getTitle(), $target->getCapacity()));
        $multi = curl_multi_init();
        $handles = [];
        foreach ($tokens as $token) {
            $handle = $this->request($url.'/api/registrations', ['event' => '/api/events/'.$target->getId()], $token);
            curl_multi_add_handle($multi, $handle);
            $handles[] = $handle;
        }
        do {
            curl_multi_exec($multi, $running);
            curl_multi_select($multi);
        } while ($running > 0);

        $statuses = [];
        foreach ($handles as $handle) {
            $code = curl_getinfo($handle, \CURLINFO_RESPONSE_CODE);
            $statuses[$code] = ($statuses[$code] ?? 0) + 1;
            curl_multi_remove_handle($multi, $handle);
        }
        curl_multi_close($multi);
        ksort($statuses);

        // 5. Verdict, d'après la base
        $this->em->clear();
        $count = $this->em->getRepository(Registration::class)->count(['event' => $target->getId()]);
        $io->table(['Code HTTP', 'Réponses'], array_map(null, array_keys($statuses), array_values($statuses)));
        $io->text(\sprintf('Inscrits en base : %d / %d places', $count, $target->getCapacity()));
        if ($count > $target->getCapacity()) {
            $io->error('SURRÉSERVATION : la jauge a été dépassée !');

            return Command::FAILURE;
        }
        $io->success('La jauge est respectée.');

        return Command::SUCCESS;
    }

    /** @return array{int, string} */
    private function post(string $url, array $json): array
    {
        $handle = $this->request($url, $json);
        $body = (string) curl_exec($handle);

        return [curl_getinfo($handle, \CURLINFO_RESPONSE_CODE), $body];
    }

    private function request(string $url, array $json, ?string $token = null): \CurlHandle
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json'];
        if (null !== $token) {
            $headers[] = 'Authorization: Bearer '.$token;
        }
        $handle = curl_init($url);
        curl_setopt_array($handle, [
            \CURLOPT_POST => true,
            \CURLOPT_POSTFIELDS => json_encode($json),
            \CURLOPT_HTTPHEADER => $headers,
            \CURLOPT_RETURNTRANSFER => true,
            \CURLOPT_TIMEOUT => 30,
        ]);

        return $handle;
    }
}
