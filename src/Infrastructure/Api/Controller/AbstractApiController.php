<?php

declare(strict_types=1);

namespace App\Infrastructure\Api\Controller;

use App\Application\Common\DTO\ArrayableInterface;
use App\Application\Exception\ValidationException;
use App\Application\Item\Service\ItemService;
use App\Domain\Common\ValueObject\OwnerId;
use App\Domain\Item\Entity\Item;
use App\Domain\Item\Exception\ItemNotFoundException;
use App\Domain\User\Entity\User;
use App\Infrastructure\Security\OwnerAccess;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController as BaseAbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Serializer\Exception\MissingConstructorArgumentsException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

/**
 * Abstract base controller for API endpoints providing common validation utilities.
 */
abstract class AbstractApiController extends BaseAbstractController
{
    /**
     * Pagination contract (also enforced in parsePagination() and documented
     * in every list endpoint's OA parameters). Public so the consistency guard
     * (ValidationConsistencyTest) can pin the spec values to this source.
     */
    public const int DEFAULT_LIMIT = 50;

    public const int MIN_LIMIT = 1;

    public const int MAX_LIMIT = 100;

    public const int DEFAULT_OFFSET = 0;

    /**
     * Deserialize and validate a DTO from request content.
     *
     * A body that parses but omits required constructor arguments is reported
     * as a validation failure rather than allowed to escape as a 500: the shape
     * is readable, the values are missing, and `details` tells the client which.
     *
     * @param class-string<object> $dtoClass
     *
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     * @throws ValidationException
     */
    protected function deserializeAndValidate(string $content, string $dtoClass, SerializerInterface $serializer, ValidatorInterface $validator): object
    {
        $dto = $this->deserialize($content, $dtoClass, $serializer);
        $this->assertValid($dto, $validator);

        return $dto;
    }

    /**
     * Deserializes request content into a DTO without validating it.
     *
     * Callers that enrich the DTO after deserialization (e.g. with presence
     * flags the serializer cannot see) validate once afterwards via
     * {@see self::assertValid()}, so a client-supplied constructor argument
     * cannot skew the pre-enrichment pass.
     *
     * @param class-string<object> $dtoClass
     *
     * @throws \Symfony\Component\Serializer\Exception\ExceptionInterface
     * @throws ValidationException
     */
    protected function deserialize(string $content, string $dtoClass, SerializerInterface $serializer): object
    {
        try {
            return $serializer->deserialize($content, $dtoClass, 'json');
        } catch (MissingConstructorArgumentsException $missingConstructorArgumentsException) {
            throw new ValidationException('Validation failed', \array_map(
                $this->toWireFieldName(...),
                $missingConstructorArgumentsException->getMissingConstructorArguments(),
            ));
        }
    }

    /**
     * Validates an already built DTO (e.g. after the controller enriched it)
     * and reports violations through the same 422 path as deserializeAndValidate().
     *
     * @throws ValidationException
     */
    protected function assertValid(object $dto, ValidatorInterface $validator): void
    {
        $errors = $validator->validate($dto);
        if (0 === \count($errors)) {
            return;
        }

        $messages = [];
        foreach ($errors as $error) {
            $messages[] = $error->getMessage();
        }

        throw new ValidationException('Validation failed', $messages);
    }

    /**
     * The serializer reports constructor parameter names (`isActive`), while
     * the wire contract is snake_case (`is_active`) because framework.yaml
     * installs CamelCaseToSnakeCaseNameConverter.
     */
    private function toWireFieldName(string $parameter): string
    {
        return \sprintf('Missing required field: %s', \strtolower((string) \preg_replace('/(?<!^)[A-Z]/', '_$0', $parameter)));
    }

    /**
     * Build a standardized error envelope.
     *
     * `message` is omitted when null, preserving the 401/500 contract which
     * answers with the error label only. `details` carries the per-field list
     * for validation errors.
     *
     * @param array<int, string>|null $details
     */
    protected function errorResponse(int $status, string $error, ?string $message = null, ?array $details = null): JsonResponse
    {
        /** @var array<string, mixed> $payload */
        $payload = ['error' => $error];

        if (null !== $message) {
            $payload['message'] = $message;
        }

        if (null !== $details) {
            $payload['details'] = $details;
        }

        return new JsonResponse($payload, $status);
    }

    protected function unauthorized(?string $message = null): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_UNAUTHORIZED, 'Unauthorized', $message);
    }

    protected function forbidden(string $message): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_FORBIDDEN, 'Forbidden', $message);
    }

    protected function notFound(string $message): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_NOT_FOUND, 'Not Found', $message);
    }

    /**
     * Client-input errors carry a stable, generic `message`; the specifics of
     * why the input was rejected go under `details`, so the public contract
     * never depends on internal exception wording.
     *
     * @param array<int, string>|null $details
     */
    protected function badRequest(string $message, ?array $details = null): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_BAD_REQUEST, 'Bad Request', $message, $details);
    }

    /**
     * @param array<int, string>|null $details
     */
    protected function unprocessable(string $message, ?array $details = null): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_UNPROCESSABLE_ENTITY, 'Unprocessable Entity', $message, $details);
    }

    protected function conflict(string $message): JsonResponse
    {
        return $this->errorResponse(Response::HTTP_CONFLICT, 'Conflict', $message);
    }

    /**
     * DTO-validation failures: 422 with the list of per-field messages under
     * `details` and the fixed label `'Validation failed'` as `message`.
     *
     * Thin delegate to `unprocessable()`: the literal lives here so the six
     * call sites do not duplicate it, and the response body is byte-identical
     * to a direct `unprocessable('Validation failed', $errors)` call.
     *
     * @param string[] $errors
     */
    protected function createValidationErrorResponse(array $errors): JsonResponse
    {
        return $this->unprocessable('Validation failed', $errors);
    }

    /**
     * Serialize a list of ArrayableInterface DTOs to plain snake_case arrays.
     *
     * JsonResponse encodes objects with json_encode, which would leak the DTO
     * property names (camelCase) and raw \DateTimeImmutable objects instead of
     * the documented snake_case/ATOM contract. Routing the list through
     * toArray() keeps list payloads identical in shape to single-resource ones.
     *
     * @param array<ArrayableInterface> $dtos
     *
     * @return array<array<string, mixed>>
     */
    protected function toArrayPayload(array $dtos): array
    {
        return \array_map(
            static fn (ArrayableInterface $dto): array => $dto->toArray(),
            $dtos,
        );
    }

    /**
     * Authorization rule for item and collection mutations: the owner of the
     * resource or an administrator may manage it. Social content moderation is
     * handled by `App\Infrastructure\Security\Voter\SocialContentVoter` instead.
     *
     * A delegate to `OwnerAccess::isOwnerOrAdmin()` (fwd-5, replacing fwd-14's
     * `User::isOwnerOrAdminOf()`); kept as a method so the item call sites read as
     * a guard rather than as a domain call.
     */
    protected function canManage(User $user, OwnerId $ownerId): bool
    {
        return OwnerAccess::isOwnerOrAdmin($user, $ownerId);
    }

    /**
     * Owner-or-admin guard for item and collection mutations: throws `AccessDeniedException`
     * instead of answering 403 inline, so the `kernel.exception` subscriber
     * renders the single 403 envelope. The rule itself is unchanged.
     *
     * @throws AccessDeniedException
     */
    protected function denyUnlessCanManage(User $user, OwnerId $ownerId): void
    {
        if (!$this->canManage($user, $ownerId)) {
            throw new AccessDeniedException('Forbidden');
        }
    }

    /**
     * The authenticated caller, or an exception answered as the single 401
     * envelope. Throwing instead of returning keeps every guarded action free
     * of the repeated narrow-and-return preamble.
     *
     * The challenge argument is required by the exception constructor but never
     * reaches the wire: the subscriber answers with a fresh body, so this 401
     * stays byte-identical to the inline ones it replaced. Any other thrower of
     * this exception on `/api` would have its message flattened the same way.
     *
     * @throws UnauthorizedHttpException
     */
    protected function getUserOrThrow(): User
    {
        $user = $this->getUser();

        if (!$user instanceof User) {
            throw new UnauthorizedHttpException('Bearer');
        }

        return $user;
    }

    /**
     * Load an item by raw id, mapping both a malformed UUID and a missing item
     * to null so the caller can answer 404.
     */
    protected function findItemOrNull(string $itemId, ItemService $itemService): ?Item
    {
        try {
            return $itemService->getById($itemId);
        } catch (ItemNotFoundException|\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Parse and validate the ?limit/?offset pagination query parameters.
     *
     * @throws \InvalidArgumentException
     *
     * @return array{int, int} [limit, offset]; limit defaults to self::DEFAULT_LIMIT (self::MIN_LIMIT..self::MAX_LIMIT), offset to self::DEFAULT_OFFSET (>= 0)
     */
    protected function parsePagination(Request $request): array
    {
        // The whole bag is read on purpose: InputBag::get() throws
        // BadRequestException (an UnexpectedValueException) on a non-scalar value such
        // as ?limit[]=1, which no catch(\InvalidArgumentException) can convert into the
        // API envelope. Reading the raw array keeps every type decision here.
        $query = $request->query->all();
        $limit = $query['limit'] ?? null;
        $offset = $query['offset'] ?? null;

        // int is accepted because the test client stringifies its parameter array
        // (browser-kit Request::__construct casts every value to string), so an int
        // can only ever arrive from a programmatic call - and ctype_digit() emits a
        // deprecation for any non-string, hence the explicit cast below.
        if (null !== $limit && '' !== $limit && ((!\is_string($limit) && !\is_int($limit)) || !\ctype_digit((string) $limit))) {
            throw new \InvalidArgumentException('Invalid limit: must be a non-negative integer');
        }

        if (null !== $offset && '' !== $offset && ((!\is_string($offset) && !\is_int($offset)) || !\ctype_digit((string) $offset))) {
            throw new \InvalidArgumentException('Invalid offset: must be a non-negative integer');
        }

        $limit = (int) ($limit ?? self::DEFAULT_LIMIT);
        $offset = (int) ($offset ?? self::DEFAULT_OFFSET);

        if ($limit < self::MIN_LIMIT || $limit > self::MAX_LIMIT) {
            throw new \InvalidArgumentException(\sprintf('Invalid limit: must be between %d and %d', self::MIN_LIMIT, self::MAX_LIMIT));
        }

        if ($offset < 0) {
            throw new \InvalidArgumentException('Invalid offset: must be a non-negative integer');
        }

        return [$limit, $offset];
    }
}
