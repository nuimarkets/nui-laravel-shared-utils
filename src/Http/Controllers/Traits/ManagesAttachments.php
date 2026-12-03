<?php

namespace NuiMarkets\LaravelSharedUtils\Http\Controllers\Traits;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Helper methods for attachment CRUD operations in controllers.
 * Includes tenant isolation and authorization checks.
 *
 * Supports both Laravel auth guards and JWT-based authentication.
 * For JWT services, pass the user object from Request::user().
 */
trait ManagesAttachments
{
    /**
     * Verify attachment belongs to entity and tenant.
     *
     * Fails closed: access is refused when no user resolves, when either the
     * user or the entity carries no tenant id, or when the two differ. This
     * refuses a caller with cross-tenant authority (an administrator) too,
     * whatever it checked before calling: serve it through a separate path
     * with its own authorization, or override this method to admit it before
     * deferring to the trait's check. Override
     * attachmentUserTenantId() or attachmentEntityTenantId() when a user or
     * entity carries its tenant under another attribute.
     *
     * @param  mixed  $entity  The parent entity
     * @param  mixed  $attachment  The attachment to verify
     * @param  mixed|null  $user  User object (from Request::user() for JWT, or null to use auth())
     *
     * @throws NotFoundHttpException
     * @throws AuthorizationException
     */
    protected function authorizeAttachmentAccess($entity, $attachment, $user = null): void
    {
        // Verify attachment belongs to entity
        if (! $entity->attachments->contains('id', $attachment->id)) {
            throw new NotFoundHttpException('Attachment not found');
        }

        // Get user from parameter or fall back to auth guard
        $user = $user ?? (auth()->check() ? auth()->user() : null);

        if (! $user) {
            throw new AuthorizationException('Unauthorized access to attachment');
        }

        $userTenantId = $this->attachmentUserTenantId($user);
        $entityTenantId = $this->attachmentEntityTenantId($entity);

        if (! $this->sameAttachmentTenant($userTenantId, $entityTenantId)) {
            throw new AuthorizationException('Unauthorized access to attachment');
        }
    }

    /**
     * Tenant id of the user requesting an attachment: the first non-blank of
     * tenant_uuid, tenant_id and org_id (where JWTUser carries it).
     *
     * @param  mixed  $user
     */
    protected function attachmentUserTenantId($user): mixed
    {
        return $this->firstFilledAttachmentAttribute($user, ['tenant_uuid', 'tenant_id', 'org_id']);
    }

    /**
     * Tenant id of the entity that owns the attachment: the first non-blank
     * of tenant_uuid and tenant_id.
     *
     * @param  mixed  $entity
     */
    protected function attachmentEntityTenantId($entity): mixed
    {
        return $this->firstFilledAttachmentAttribute($entity, ['tenant_uuid', 'tenant_id']);
    }

    /**
     * Compare two tenant ids by their string form, so a string org_id matches
     * the same tenant stored as an integer. A blank id, or anything other than
     * a string, an integer or a stringable object, never matches, so a
     * resolver override that returns a blank id is refused here.
     */
    private function sameAttachmentTenant(mixed $a, mixed $b): bool
    {
        foreach ([$a, $b] as $value) {
            if (! is_string($value) && ! is_int($value) && ! $value instanceof \Stringable) {
                return false;
            }

            if (trim((string) $value) === '') {
                return false;
            }
        }

        return (string) $a === (string) $b;
    }

    /**
     * @param  mixed  $target
     * @param  array<int, string>  $keys
     */
    private function firstFilledAttachmentAttribute($target, array $keys): mixed
    {
        foreach ($keys as $key) {
            $value = data_get($target, $key);
            if (! blank($value)) {
                return $value;
            }
        }

        return null;
    }

    /**
     * List attachments for an entity.
     */
    protected function listAttachmentsResponse($entity): JsonResponse
    {
        $attachments = $entity->attachments->map(function ($attachment) {
            return [
                'uuid' => $attachment->uuid,
                'file_name' => $attachment->file_name,
                'file_size' => $attachment->file_size,
                'type' => $attachment->type,
                'path' => $attachment->bucket_path,
                'created_at' => $attachment->created_at?->toIso8601String(),
            ];
        });

        return new JsonResponse([
            'data' => $attachments,
            'meta' => ['code' => 200],
        ]);
    }

    /**
     * Stream download response for attachment with authorization.
     *
     * @param  mixed  $attachment  The attachment to download
     * @param  string  $diskName  S3 disk name
     * @param  object  $entity  Parent entity the attachment is authorized against
     * @param  mixed|null  $user  User object (from Request::user() for JWT, or null to use auth())
     */
    protected function downloadAttachmentResponse(
        $attachment,
        string $diskName,
        object $entity,
        $user = null
    ): StreamedResponse {
        $this->authorizeAttachmentAccess($entity, $attachment, $user);

        if (! $attachment->bucket_path) {
            throw new NotFoundHttpException('Attachment file path not found');
        }

        if (! Storage::disk($diskName)->exists($attachment->bucket_path)) {
            throw new NotFoundHttpException('Attachment file not found in storage');
        }

        return Storage::disk($diskName)->response(
            $attachment->bucket_path,
            $attachment->file_name
        );
    }

    /**
     * Upload success response.
     */
    protected function uploadSuccessResponse(array $attachments, int $count): JsonResponse
    {
        return new JsonResponse([
            'data' => [
                'message' => sprintf('%d attachment(s) uploaded successfully.', $count),
                'attachments' => array_map(function ($attachment) {
                    return [
                        'uuid' => $attachment->uuid,
                        'file_name' => $attachment->file_name,
                        'file_size' => $attachment->file_size,
                        'type' => $attachment->type,
                        'path' => $attachment->bucket_path,
                    ];
                }, $attachments),
            ],
            'meta' => ['code' => 201],
        ], 201);
    }

    /**
     * Delete success response.
     */
    protected function deleteAttachmentResponse(): JsonResponse
    {
        return new JsonResponse([
            'meta' => [
                'message' => 'Attachment deleted successfully.',
                'code' => 200,
            ],
        ]);
    }

    /**
     * Error response for attachment operations (JSON:API format).
     */
    protected function attachmentErrorResponse(string $message, int $code = 400): JsonResponse
    {
        return new JsonResponse([
            'errors' => [
                [
                    'status' => (string) $code,
                    'detail' => $message,
                ],
            ],
        ], $code);
    }
}
