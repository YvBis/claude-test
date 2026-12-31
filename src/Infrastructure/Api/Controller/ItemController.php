<?php

declare(strict_types=1);

namespace App\Infrastructure\Api\Controller;

use App\Application\Collection\Service\CollectionService;
use App\Application\Comment\Service\CommentService;
use App\Application\Exception\ValidationException;
use App\Application\Item\DTO\CreateItemDTO;
use App\Application\Item\DTO\ItemDetailDTO;
use App\Application\Item\DTO\UpdateItemDTO;
use App\Application\Item\Service\ItemService;
use App\Application\Like\Service\LikeService;
use App\Domain\Collection\Exception\CollectionNotFoundException;
use App\Domain\Common\Constant\SlotLimits;
use App\Domain\Common\ValueObject\OwnerId;
use App\Domain\Item\Entity\Item;
use App\Domain\Item\Exception\ItemNotFoundException;
use App\Domain\User\Entity\User;
use App\Infrastructure\Security\OwnerAccess;
use OpenApi\Attributes as OA;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Serializer\Exception\NotEncodableValueException;
use Symfony\Component\Serializer\Exception\NotNormalizableValueException;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Validator\Validator\ValidatorInterface;

final class ItemController extends AbstractApiController
{
    #[Route('/api/collections/{collectionId}/items', name: 'api_item_list_by_collection', methods: ['GET'])]
    #[OA\Get(
        path: '/api/collections/{collectionId}/items',
        security: [['Bearer' => []], []],
        summary: 'List items of a collection',
        description: 'Returns a paginated list of items of a collection. Guests may read it. Optional filters: name (substring) and tags (AND semantics).',
        parameters: [
            new OA\Parameter(name: 'collectionId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: self::DEFAULT_LIMIT, minimum: self::MIN_LIMIT, maximum: self::MAX_LIMIT)),
            new OA\Parameter(name: 'offset', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: self::DEFAULT_OFFSET, minimum: self::DEFAULT_OFFSET)),
            new OA\Parameter(name: 'name', in: 'query', required: false, description: 'Substring match on item name (case-insensitive)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'tags[]', in: 'query', required: false, description: 'Item must have all given tags (AND). Repeat the parameter (tags[]=a&tags[]=b); a single ?tags=a or a nested value is rejected with 400', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string'))),
        ],
        tags: ['Items'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Items retrieved successfully',
                content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Item')),
            ),
            new OA\Response(response: 400, description: 'Bad request (invalid limit/offset, or a filter that is not of the documented type, e.g. ?name[]=x or ?tags=x)', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 404, description: 'Collection not found', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function listByCollection(string $collectionId, Request $request, CollectionService $collectionService, ItemService $itemService): JsonResponse
    {
        try {
            $collection = $collectionService->getById($collectionId);
        } catch (CollectionNotFoundException|\InvalidArgumentException) {
            return $this->notFound('Collection not found');
        }

        try {
            // Structural parameters first, so ?name[]=x&limit=abc reports the
            // pagination error rather than the filter one.
            [$limit, $offset] = $this->parsePagination($request);
            [$name, $tagNames] = $this->parseFilters($request);
            $items = $itemService->listByCollection($collection->getId(), $limit, $offset, $name, $tagNames);
        } catch (\InvalidArgumentException $invalidArgumentException) {
            return $this->badRequest('Invalid query parameters', [$invalidArgumentException->getMessage()]);
        }

        return new JsonResponse($this->toArrayPayload($itemService->toDTOList($items)), Response::HTTP_OK);
    }

    #[Route('/api/items', name: 'api_item_list_own', methods: ['GET'])]
    #[OA\Get(
        path: '/api/items',
        security: [['Bearer' => []]],
        summary: 'List items',
        description: 'Returns a paginated list of items. Without an "owner" parameter — the authenticated user\'s own items; with "owner" — that user\'s items (any authenticated user, guests excluded). Optional filters: name (substring) and tags (AND semantics).',
        parameters: [
            new OA\Parameter(name: 'limit', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: self::DEFAULT_LIMIT, minimum: self::MIN_LIMIT, maximum: self::MAX_LIMIT)),
            new OA\Parameter(name: 'offset', in: 'query', required: false, schema: new OA\Schema(type: 'integer', default: self::DEFAULT_OFFSET, minimum: self::DEFAULT_OFFSET)),
            new OA\Parameter(name: 'owner', in: 'query', required: false, description: "User ID whose items to list. Omit to list the authenticated user's own items.", schema: new OA\Schema(type: 'string', format: 'uuid')),
            new OA\Parameter(name: 'name', in: 'query', required: false, description: 'Substring match on item name (case-insensitive)', schema: new OA\Schema(type: 'string')),
            new OA\Parameter(name: 'tags[]', in: 'query', required: false, description: 'Item must have all given tags (AND). Repeat the parameter (tags[]=a&tags[]=b); a single ?tags=a or a nested value is rejected with 400', schema: new OA\Schema(type: 'array', items: new OA\Items(type: 'string'))),
        ],
        tags: ['Items'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Items retrieved successfully',
                content: new OA\JsonContent(type: 'array', items: new OA\Items(ref: '#/components/schemas/Item')),
            ),
            new OA\Response(response: 400, description: 'Bad request (invalid limit/offset, or a filter that is not of the documented type, e.g. ?name[]=x or ?tags=x)', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function listOwn(Request $request, ItemService $itemService): JsonResponse
    {
        $user = $this->getUserOrThrow();

        try {
            // Structural parameters first, so ?name[]=x&limit=abc reports the
            // pagination error rather than the filter one.
            [$limit, $offset] = $this->parsePagination($request);
            [$name, $tagNames] = $this->parseFilters($request);
            $ownerId = $this->parseOwner($request, $user);
            $items = $itemService->listByOwner(
                $ownerId,
                $limit,
                $offset,
                $name,
                $tagNames,
            );
        } catch (\InvalidArgumentException $invalidArgumentException) {
            return $this->badRequest('Invalid query parameters', [$invalidArgumentException->getMessage()]);
        }

        return new JsonResponse($this->toArrayPayload($itemService->toDTOList($items)), Response::HTTP_OK);
    }

    #[Route('/api/items/{id}', name: 'api_item_get', methods: ['GET'])]
    #[OA\Get(
        path: '/api/items/{id}',
        security: [['Bearer' => []], []],
        summary: 'Get an item by ID',
        description: 'Returns a single item. Guests may read it; liked_by_me is false for them.',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        tags: ['Items'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'Item retrieved successfully',
                content: new OA\JsonContent(ref: '#/components/schemas/ItemDetail'),
            ),
            new OA\Response(response: 404, description: 'Item not found', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function get(
        string $id,
        ItemService $itemService,
        LikeService $likeService,
        CommentService $commentService,
    ): JsonResponse {
        try {
            $item = $itemService->getById($id);
        } catch (ItemNotFoundException|\InvalidArgumentException) {
            return $this->notFound('Item not found');
        }

        $user = $this->getUser();
        $likedByMe = $likeService->isLikedBy($user instanceof User ? $user : null, $item);

        $detail = ItemDetailDTO::fromItem(
            $item,
            $likeService->countByItem($item->getId()),
            $commentService->countByItem($item->getId()),
            $likedByMe,
        );

        return new JsonResponse($detail->toArray(), Response::HTTP_OK);
    }

    #[Route('/api/collections/{collectionId}/items', name: 'api_item_create', methods: ['POST'])]
    #[OA\Post(
        path: '/api/collections/{collectionId}/items',
        security: [['Bearer' => []]],
        summary: 'Create an item in a collection',
        description: 'Creates an item in a collection. Only the collection owner or an admin may create. Tags are found-or-created.',
        parameters: [
            new OA\Parameter(name: 'collectionId', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                required: ['name'],
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: Item::MAX_NAME_LENGTH, example: '1984'),
                    new OA\Property(property: 'tags', type: 'array', maxItems: Item::MAX_TAGS_PER_ITEM, items: new OA\Items(type: 'string'), example: ['scifi', 'dystopia']),
                    new OA\Property(
                        property: 'slots',
                        type: 'array',
                        maxItems: SlotLimits::MAX_SLOTS_PER_ITEM,
                        required: ['type', 'slot', 'value'],
                        description: 'Slots to set; value null or omitted leaves the slot empty',
                        items: new OA\Items(
                            type: 'object',
                            required: ['type', 'slot', 'value'],
                            properties: [
                                new OA\Property(property: 'type', type: 'string', enum: ['text', 'number', 'date', 'bool']),
                                new OA\Property(property: 'slot', type: 'integer', minimum: SlotLimits::MIN_SLOT, maximum: SlotLimits::MAX_SLOTS_PER_TYPE),
                                new OA\Property(
                                    property: 'value',
                                    anyOf: [
                                        new OA\Schema(type: 'string', nullable: true),
                                        new OA\Schema(type: 'number', nullable: true),
                                        new OA\Schema(type: 'boolean', nullable: true),
                                    ],
                                    description: 'Must match slot type: number -> JSON number, bool -> JSON boolean, date -> ISO-8601 string, text -> string; null leaves the slot empty',
                                ),
                            ],
                        ),
                    ),
                ],
                type: 'object',
            ),
        ),
        tags: ['Items'],
        responses: [
            new OA\Response(response: 201, description: 'Item created', content: new OA\JsonContent(ref: '#/components/schemas/Item')),
            new OA\Response(response: 400, description: 'Bad request (malformed body)', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 422, description: 'Validation error or invalid slot value', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 404, description: 'Collection not found', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function create(
        string $collectionId,
        Request $request,
        CollectionService $collectionService,
        ItemService $itemService,
        SerializerInterface $serializer,
        ValidatorInterface $validator,
    ): JsonResponse {
        $user = $this->getUserOrThrow();

        try {
            $dto = $this->deserializeAndValidate($request->getContent(), CreateItemDTO::class, $serializer, $validator);
        } catch (ValidationException $validationException) {
            return $this->createValidationErrorResponse($validationException->getDetails());
        } catch (NotEncodableValueException|NotNormalizableValueException) {
            return $this->badRequest('Malformed request body');
        }

        try {
            $collection = $collectionService->getById($collectionId);
        } catch (CollectionNotFoundException|\InvalidArgumentException) {
            return $this->notFound('Collection not found');
        }

        $this->denyUnlessCanManage($user, $collection->getOwnerId());

        try {
            $item = $itemService->create($dto, $collection);
        } catch (\InvalidArgumentException $invalidArgumentException) {
            return $this->unprocessable('Invalid content', [$invalidArgumentException->getMessage()]);
        }

        return new JsonResponse($itemService->toDTO($item)->toArray(), Response::HTTP_CREATED);
    }

    #[Route('/api/items/{id}', name: 'api_item_update', methods: ['PATCH'])]
    #[OA\Patch(
        path: '/api/items/{id}',
        security: [['Bearer' => []]],
        summary: 'Update an item',
        description: 'Partially updates an item (name, tags — replaced by list, slots — merged; null clears a slot). Only the item owner or an admin may update.',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\JsonContent(
                properties: [
                    new OA\Property(property: 'name', type: 'string', maxLength: Item::MAX_NAME_LENGTH, example: 'Nineteen Eighty-Four'),
                    new OA\Property(property: 'tags', type: 'array', maxItems: Item::MAX_TAGS_PER_ITEM, items: new OA\Items(type: 'string')),
                    new OA\Property(
                        property: 'slots',
                        type: 'array',
                        maxItems: SlotLimits::MAX_SLOTS_PER_ITEM,
                        description: 'Slots to merge; value null or omitted clears the slot',
                        items: new OA\Items(
                            type: 'object',
                            required: ['type', 'slot', 'value'],
                            properties: [
                                new OA\Property(property: 'type', type: 'string', enum: ['text', 'number', 'date', 'bool']),
                                new OA\Property(property: 'slot', type: 'integer', minimum: SlotLimits::MIN_SLOT, maximum: SlotLimits::MAX_SLOTS_PER_TYPE),
                                new OA\Property(
                                    property: 'value',
                                    anyOf: [
                                        new OA\Schema(type: 'string', nullable: true),
                                        new OA\Schema(type: 'number', nullable: true),
                                        new OA\Schema(type: 'boolean', nullable: true),
                                    ],
                                    description: 'Must match slot type: number -> JSON number, bool -> JSON boolean, date -> ISO-8601 string, text -> string; null clears the slot',
                                ),
                            ],
                        ),
                    ),
                ],
                type: 'object',
            ),
        ),
        tags: ['Items'],
        responses: [
            new OA\Response(response: 200, description: 'Item updated', content: new OA\JsonContent(ref: '#/components/schemas/Item')),
            new OA\Response(response: 400, description: 'Bad request (malformed body)', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 422, description: 'Empty body or invalid slot value', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 404, description: 'Item not found', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function update(
        string $id,
        Request $request,
        ItemService $itemService,
        SerializerInterface $serializer,
        ValidatorInterface $validator,
    ): JsonResponse {
        $user = $this->getUserOrThrow();

        try {
            $dto = $this->deserializeAndValidate($request->getContent(), UpdateItemDTO::class, $serializer, $validator);
        } catch (ValidationException $validationException) {
            return $this->createValidationErrorResponse($validationException->getDetails());
        } catch (NotEncodableValueException|NotNormalizableValueException) {
            return $this->badRequest('Malformed request body');
        }

        try {
            $item = $itemService->getById($id);
        } catch (ItemNotFoundException|\InvalidArgumentException) {
            return $this->notFound('Item not found');
        }

        $this->denyUnlessCanManage($user, $item->getCollection()->getOwnerId());

        if (!$dto->hasChanges()) {
            return $this->unprocessable('At least one field must be provided for update');
        }

        try {
            $updatedItem = $itemService->update($dto, $item);
        } catch (\InvalidArgumentException $invalidArgumentException) {
            return $this->unprocessable('Invalid content', [$invalidArgumentException->getMessage()]);
        }

        return new JsonResponse($itemService->toDTO($updatedItem)->toArray(), Response::HTTP_OK);
    }

    #[Route('/api/items/{id}', name: 'api_item_delete', methods: ['DELETE'])]
    #[OA\Delete(
        path: '/api/items/{id}',
        security: [['Bearer' => []]],
        summary: 'Delete an item',
        description: 'Deletes an item if it belongs to a collection of the authenticated user, or the user is an admin.',
        parameters: [
            new OA\Parameter(name: 'id', in: 'path', required: true, schema: new OA\Schema(type: 'string')),
        ],
        tags: ['Items'],
        responses: [
            new OA\Response(response: 204, description: 'Item deleted successfully (no content)'),
            new OA\Response(response: 401, description: 'Unauthorized', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 403, description: 'Forbidden', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
            new OA\Response(response: 404, description: 'Item not found', content: new OA\JsonContent(ref: '#/components/schemas/Error')),
        ],
    )]
    public function delete(string $id, ItemService $itemService): JsonResponse
    {
        $user = $this->getUserOrThrow();

        try {
            $item = $itemService->getById($id);
        } catch (ItemNotFoundException|\InvalidArgumentException) {
            return $this->notFound('Item not found');
        }

        $this->denyUnlessCanManage($user, $item->getCollection()->getOwnerId());

        $itemService->delete($item);

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    /**
     * Resolves the owner scope: explicit ?owner={uuid}, or the caller's own
     * id when omitted. Reads the raw query bag like CollectionController —
     * InputBag accessors throw an unconvertible BadRequestException on
     * non-scalar values.
     */
    private function parseOwner(Request $request, User $user): OwnerId
    {
        $owner = $request->query->all()['owner'] ?? null;

        if (null === $owner) {
            return OwnerAccess::ownerIdOf($user);
        }

        if (!\is_string($owner)) {
            throw new \InvalidArgumentException('Invalid owner id');
        }

        return OwnerId::fromString($owner);
    }

    /**
     * @throws \InvalidArgumentException if a filter has the wrong shape
     *
     * @return array{0: ?string, 1: array<string>}
     */
    private function parseFilters(Request $request): array
    {
        // See CollectionController::list(): InputBag::get() and InputBag::all($key)
        // both throw a BadRequestException that no catch(\InvalidArgumentException)
        // can convert into the API envelope, so the raw bag is read instead.
        $query = $request->query->all();

        $name = $query['name'] ?? null;
        if (null !== $name && !\is_string($name)) {
            throw new \InvalidArgumentException('Invalid name: must be a string');
        }

        $rawTags = $query['tags'] ?? [];
        if (!\is_array($rawTags)) {
            throw new \InvalidArgumentException('Invalid tags: must be an array of strings');
        }

        $tagNames = [];
        foreach ($rawTags as $tag) {
            // A nested array (?tags[0][x]=1) is rejected rather than dropped: a
            // silently discarded filter would widen the result set without saying so.
            if (!\is_string($tag)) {
                throw new \InvalidArgumentException('Invalid tags: must be an array of strings');
            }

            $tagNames[] = $tag;
        }

        return [$name, $tagNames];
    }
}
