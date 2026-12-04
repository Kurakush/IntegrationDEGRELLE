<?php

namespace App\Tests\Api;

use ApiPlatform\Test\Client;
use App\Entity\Event;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Ticket 1 : inscription à un événement avec gestion de la jauge.
 *
 * Plusieurs clients (un par utilisateur) sont utilisés dans un même test : on vérifie donc le code HTTP
 * sur chaque réponse ($response->getStatusCode()), car assertResponseStatusCodeSame() ne regarde
 * que la dernière requête du dernier client créé.
 */
final class RegistrationTest extends ApiTestCase
{
    public function testRegistrationIsRefusedWhenEventIsFull(): void
    {
        $event = $this->createEvent(capacity: 1);
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $alice = $this->createAuthenticatedClient('alice@eventflow.test');
        $bob = $this->createAuthenticatedClient('bob@eventflow.test');

        $this->assertSame(201, $this->register($alice, $event)->getStatusCode());

        $response = $this->register($bob, $event);
        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Cet événement est complet.', $response->toArray(false)['detail']);
    }

    public function testUserCannotSeeOtherUsersRegistrations(): void
    {
        $event = $this->createEvent();
        $this->createUser('alice@eventflow.test');
        $this->createUser('bob@eventflow.test');
        $alice = $this->createAuthenticatedClient('alice@eventflow.test');
        $bob = $this->createAuthenticatedClient('bob@eventflow.test');

        $aliceRegistrationId = $this->register($alice, $event)->toArray()['id'];

        // La liste de Bob est vide : l'inscription d'Alice n'y apparaît pas
        $this->assertSame(0, $bob->request('GET', '/api/registrations')->toArray()['totalItems']);
        // Bob ne peut ni lire ni annuler l'inscription d'Alice
        $this->assertSame(403, $bob->request('GET', '/api/registrations/'.$aliceRegistrationId)->getStatusCode());
        $this->assertSame(403, $bob->request('DELETE', '/api/registrations/'.$aliceRegistrationId)->getStatusCode());
        // Alice, elle, voit bien son inscription
        $this->assertSame(1, $alice->request('GET', '/api/registrations')->toArray()['totalItems']);
    }

    public function testUserCannotRegisterTwiceToTheSameEvent(): void
    {
        $event = $this->createEvent();
        $this->createUser('alice@eventflow.test');
        $alice = $this->createAuthenticatedClient('alice@eventflow.test');

        $this->register($alice, $event);
        $response = $this->register($alice, $event);

        $this->assertSame(409, $response->getStatusCode());
        $this->assertSame('Vous êtes déjà inscrit à cet événement.', $response->toArray(false)['detail']);
    }

    public function testPastEventDoesNotAcceptRegistrations(): void
    {
        $event = $this->createEvent(startsAt: '-1 day');
        $this->createUser('alice@eventflow.test');
        $response = $this->register($this->createAuthenticatedClient('alice@eventflow.test'), $event);
        $this->assertSame(422, $response->getStatusCode());
    }

    public function testCancellingARegistrationFreesThePlace(): void
    {
        $event = $this->createEvent(capacity: 2);
        $this->createUser('alice@eventflow.test');
        $alice = $this->createAuthenticatedClient('alice@eventflow.test');

        $registrationId = $this->register($alice, $event)->toArray()['id'];
        $this->assertSame(1, $this->remainingPlaces($alice, $event));

        $this->assertSame(204, $alice->request('DELETE', '/api/registrations/'.$registrationId)->getStatusCode());
        $this->assertSame(2, $this->remainingPlaces($alice, $event));
    }

    public function testAnonymousUserCannotRegister(): void
    {
        $event = $this->createEvent();
        $response = static::createClient()->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
        ]);
        $this->assertSame(401, $response->getStatusCode());
    }

    private function createEvent(int $capacity = 10, string $startsAt = '+1 week'): Event
    {
        $event = (new Event())
            ->setTitle('Soirée test')
            ->setLocation('Salle 101')
            ->setCapacity($capacity)
            ->setStartsAt(new \DateTimeImmutable($startsAt));
        $this->em->persist($event);
        $this->em->flush();

        return $event;
    }

    private function register(Client $client, Event $event): ResponseInterface
    {
        return $client->request('POST', '/api/registrations', [
            'json' => ['event' => '/api/events/'.$event->getId()],
            'headers' => ['Content-Type' => 'application/ld+json'],
        ]);
    }

    private function remainingPlaces(Client $client, Event $event): int
    {
        return $client->request('GET', '/api/events/'.$event->getId())->toArray()['remainingPlaces'];
    }
}
