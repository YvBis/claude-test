<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Api\Controller;

use App\Application\User\Service\PasswordHasherInterface;
use App\Domain\User\Entity\User;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

class RegistrationControllerTest extends WebTestCase
{
    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
    }

    protected function tearDown(): void
    {
        // Clear entity manager to avoid stale references between tests
        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $entityManager->clear();

        parent::tearDown();
    }

    public function testRegisterReturns201AndUserData(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "John Doe",
            "email": "john@example.com",
            "password": "securePassword123"
        }');

        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/json');

        $response = \json_decode($this->client->getResponse()->getContent(), true);

        $this->assertArrayHasKey('id', $response);
        $this->assertSame('John Doe', $response['name']);
        $this->assertSame('john@example.com', $response['email']);
        $this->assertSame('user', $response['role']);
        $this->assertTrue($response['is_active']);
        $this->assertArrayHasKey('created_at', $response);
        $this->assertArrayHasKey('updated_at', $response);
        $this->assertArrayNotHasKey('password', $response);
    }

    public function testRegisterValidatesNameRequired(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "",
            "email": "john@example.com",
            "password": "securePassword123"
        }');

        $this->assertResponseStatusCodeSame(422);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Unprocessable Entity', $response['error']);
        $this->assertContains('Name cannot be empty', $response['details']);
    }

    public function testRegisterValidatesEmailFormat(): void
    {
        // Don't add to cleanup - invalid email won't be persisted
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "John Doe",
            "email": "not-an-email",
            "password": "securePassword123"
        }');

        $this->assertResponseStatusCodeSame(422);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Unprocessable Entity', $response['error']);
        $this->assertContains('Invalid email format', $response['details']);
    }

    public function testRegisterValidatesPasswordMinLength(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "John Doe",
            "email": "john@example.com",
            "password": "short"
        }');

        $this->assertResponseStatusCodeSame(422);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Unprocessable Entity', $response['error']);
        $this->assertContains('Password must be at least 8 characters', $response['details']);
    }

    public function testRegisterValidatesEmailMaxLengthWithOwnMessage(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], \json_encode([
            'name' => 'John Doe',
            'email' => \str_repeat('a', 290).'@example.com',
            'password' => 'securePassword123',
        ], \JSON_THROW_ON_ERROR));

        $this->assertResponseStatusCodeSame(422);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Unprocessable Entity', $response['error']);
        $this->assertSame('Validation failed', $response['message']);
        $this->assertContains('Email cannot exceed 255 characters', $response['details']);
        foreach ($response['details'] as $detail) {
            $this->assertStringNotContainsString('This value should have', $detail);
        }
    }

    public function testRegisterWithMalformedBodyReturns400(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{not-json');

        $this->assertResponseStatusCodeSame(400);
        $response = \json_decode($this->client->getResponse()->getContent(), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('Bad Request', $response['error']);
    }

    public function testRegisterReturns409WhenEmailExists(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "John Doe",
            "email": "john@example.com",
            "password": "securePassword123"
        }');
        $this->assertResponseStatusCodeSame(201);

        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "Jane Doe",
            "email": "john@example.com",
            "password": "anotherPassword456"
        }');

        $this->assertResponseStatusCodeSame(409);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('Conflict', $response['error']);
        $this->assertSame('User already exists', $response['message']);
        $this->assertStringNotContainsString('john@example.com', $response['message']);
    }

    public function testRegisterTrimsNameAndLowercasesEmail(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "  John Doe  ",
            "email": "  JOHN@EXAMPLE.COM  ",
            "password": "securePassword123"
        }');

        $this->assertResponseStatusCodeSame(201);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $this->assertSame('John Doe', $response['name']);
        $this->assertSame('john@example.com', $response['email']);
    }

    public function testUserPersistedInDatabase(): void
    {
        $this->client->request('POST', '/api/register', [], [], ['CONTENT_TYPE' => 'application/json'], '{
            "name": "John Doe",
            "email": "john@example.com",
            "password": "securePassword123"
        }');

        $this->assertResponseStatusCodeSame(201);
        $response = \json_decode($this->client->getResponse()->getContent(), true);
        $userId = $response['id'];

        $entityManager = static::getContainer()->get('doctrine.orm.entity_manager');
        $repository = $entityManager->getRepository(User::class);
        // Use the custom repository's findById which handles binary UUID conversion
        $customRepo = static::getContainer()->get(\App\Infrastructure\User\Repository\DoctrineUserRepository::class);
        $user = $customRepo->findById(\App\Domain\User\ValueObject\UserId::fromString($userId));

        $this->assertNotNull($user);
        $this->assertSame('John Doe', $user->getName());
        $this->assertSame('john@example.com', $user->getEmail()->value());
        $passwordHasher = static::getContainer()->get(PasswordHasherInterface::class);
        $this->assertInstanceOf(PasswordHasherInterface::class, $passwordHasher);
        $this->assertTrue($passwordHasher->verify($user->getPasswordHash(), 'securePassword123'));
    }
}
