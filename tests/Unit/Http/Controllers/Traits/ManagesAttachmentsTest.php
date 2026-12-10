<?php

namespace NuiMarkets\LaravelSharedUtils\Tests\Unit\Http\Controllers\Traits;

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use NuiMarkets\LaravelSharedUtils\Auth\JWTUser;
use NuiMarkets\LaravelSharedUtils\Http\Controllers\Traits\ManagesAttachments;
use NuiMarkets\LaravelSharedUtils\Tests\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class ManagesAttachmentsTest extends TestCase
{
    use ManagesAttachments;

    public function test_list_attachments_response_structure()
    {
        $entity = $this->createTestEntity();

        $response = $this->listAttachmentsResponse($entity);

        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('data', $data);
        $this->assertArrayHasKey('meta', $data);
        $this->assertEquals(200, $data['meta']['code']);
        $this->assertCount(2, $data['data']);
    }

    public function test_download_throws_not_found_for_missing_file()
    {
        Storage::fake('test-disk');

        $attachment = $this->createTestAttachment();
        $attachment->bucket_path = 'nonexistent/file.jpg';
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $user = (object) ['tenant_uuid' => 'tenant-123'];

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Attachment file not found in storage');

        $this->downloadAttachmentResponse($attachment, 'test-disk', $entity, $user);
    }

    public function test_download_throws_not_found_for_null_path()
    {
        $attachment = $this->createTestAttachment();
        $attachment->bucket_path = null;
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $user = (object) ['tenant_uuid' => 'tenant-123'];

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Attachment file path not found');

        $this->downloadAttachmentResponse($attachment, 'test-disk', $entity, $user);
    }

    public function test_download_requires_a_parent_entity()
    {
        Storage::fake('test-disk');
        Storage::disk('test-disk')->put('path/file1.jpg', 'contents');

        $attachment = $this->createTestAttachment();

        $this->expectException(\ArgumentCountError::class);

        $this->downloadAttachmentResponse($attachment, 'test-disk');
    }

    public function test_download_refuses_a_null_parent_entity()
    {
        Storage::fake('test-disk');
        Storage::disk('test-disk')->put('path/file1.jpg', 'contents');

        $attachment = $this->createTestAttachment();
        $user = (object) ['tenant_uuid' => 'tenant-123'];

        $this->expectException(\TypeError::class);

        $this->downloadAttachmentResponse($attachment, 'test-disk', null, $user);
    }

    public function test_download_refuses_another_tenants_attachment()
    {
        Storage::fake('test-disk');
        Storage::disk('test-disk')->put('path/file1.jpg', 'contents');

        $attachment = $this->createTestAttachment();
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $user = (object) ['tenant_uuid' => 'tenant-123'];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->downloadAttachmentResponse($attachment, 'test-disk', $entity, $user);
    }

    public function test_download_streams_same_tenant_attachment()
    {
        Storage::fake('test-disk');
        Storage::disk('test-disk')->put('path/file1.jpg', 'contents');

        $attachment = $this->createTestAttachment();
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $user = (object) ['tenant_uuid' => 'tenant-123'];

        $response = $this->downloadAttachmentResponse($attachment, 'test-disk', $entity, $user);

        $this->assertEquals(200, $response->getStatusCode());
    }

    public function test_authorize_attachment_access_validates_entity_relationship()
    {
        $entity = $this->createTestEntity();
        $otherEntityAttachment = (object) [
            'id' => 999,
            'uuid' => 'uuid-999',
        ];

        $this->expectException(NotFoundHttpException::class);
        $this->expectExceptionMessage('Attachment not found');

        $this->authorizeAttachmentAccess($entity, $otherEntityAttachment);
    }

    public function test_authorize_attachment_access_validates_tenant_isolation()
    {
        // Uses auth guard fallback (requires Authenticatable for actingAs)
        $user = new TestAuthUser(['tenant_uuid' => 'tenant-123']);
        $this->actingAs($user);

        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment);
    }

    // JWT approach tests: pass user directly (stdClass sufficient, no auth guard)

    public function test_authorize_with_user_parameter_validates_tenant()
    {
        // JWT approach: pass user directly, don't use auth guard
        $user = (object) ['tenant_uuid' => 'tenant-123'];
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        // Should not throw - tenants match
        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true); // Reached here = success
    }

    public function test_authorize_with_user_parameter_rejects_tenant_mismatch()
    {
        // JWT approach: pass user directly with different tenant
        $user = (object) ['tenant_uuid' => 'tenant-123'];
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_without_user_or_auth_refuses_access()
    {
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, null);
    }

    public function test_authorize_untenanted_user_is_refused_on_tenanted_entity()
    {
        $user = (object) ['name' => 'No Tenant'];
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_tenanted_user_is_refused_on_untenanted_entity()
    {
        $user = (object) ['tenant_uuid' => 'tenant-123'];
        $entity = $this->createTestEntityWithTenant(null);
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_empty_tenant_ids_do_not_match_each_other()
    {
        $user = (object) ['tenant_uuid' => ''];
        $entity = $this->createTestEntityWithTenant('');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_matches_on_tenant_id_when_no_tenant_uuid()
    {
        $user = (object) ['tenant_id' => 42];
        $entity = $this->createTestEntityWithTenant(null);
        $entity->tenant_id = 42;
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public function test_authorize_matches_jwt_user_on_org_id()
    {
        $user = new JWTUser('user-1', 'tenant-123', 'buyer');
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public function test_authorize_refuses_jwt_user_from_another_org()
    {
        $user = new JWTUser('user-1', 'tenant-123', 'buyer');
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_refuses_jwt_user_with_blank_org_id()
    {
        $user = new JWTUser('user-1', '', 'buyer');
        $entity = $this->createTestEntityWithTenant(null);
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_matches_any_user_on_org_id()
    {
        $user = (object) ['org_id' => 'tenant-123'];
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public function test_authorize_tenant_uuid_outranks_a_matching_org_id()
    {
        $user = (object) ['tenant_uuid' => 'tenant-123', 'org_id' => 'tenant-456'];
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_tenant_id_outranks_a_matching_org_id()
    {
        $user = (object) ['tenant_id' => 'tenant-123', 'org_id' => 'tenant-456'];
        $entity = $this->createTestEntityWithTenant('tenant-456');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_matches_string_org_id_to_integer_tenant_id()
    {
        $user = new JWTUser('user-1', '42', 'buyer');
        $entity = $this->createTestEntityWithTenant(null);
        $entity->tenant_id = 42;
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public function test_authorize_refuses_a_different_integer_tenant_id()
    {
        $user = new JWTUser('user-1', '42', 'buyer');
        $entity = $this->createTestEntityWithTenant(null);
        $entity->tenant_id = 43;
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public function test_authorize_refuses_a_non_scalar_tenant_id()
    {
        $user = (object) ['tenant_id' => true];
        $entity = $this->createTestEntityWithTenant('1');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
    }

    public static function mismatchedTenantIds(): array
    {
        $stringable = fn (string $v) => new class($v) implements \Stringable
        {
            public function __construct(private string $v) {}

            public function __toString(): string
            {
                return $this->v;
            }
        };

        return [
            'leading zero string vs int' => ['042', 42],
            'distinct 0e strings' => ['0e1', '0e2'],
            'numeric string vs float' => ['42', 42.0],
            'plain object' => [(object) ['id' => 'tenant-1'], 'tenant-1'],
            'different stringables' => [$stringable('tenant-1'), $stringable('tenant-2')],
        ];
    }

    /**
     * @dataProvider mismatchedTenantIds
     */
    #[DataProvider('mismatchedTenantIds')]
    public function test_authorize_refuses_tenant_ids_that_differ_as_strings(mixed $userTenant, mixed $entityTenant)
    {
        foreach ([[$userTenant, $entityTenant], [$entityTenant, $userTenant]] as [$u, $e]) {
            $user = (object) ['tenant_id' => $u];
            $entity = $this->createTestEntityWithTenant(null);
            $entity->tenant_id = $e;
            $attachment = (object) ['id' => 1];

            try {
                $this->authorizeAttachmentAccess($entity, $attachment, $user);
                $this->fail('expected AuthorizationException');
            } catch (AuthorizationException $e) {
                $this->assertSame('Unauthorized access to attachment', $e->getMessage());
            }
        }
    }

    public function test_authorize_matches_stringable_tenant_ids()
    {
        $stringable = new class implements \Stringable
        {
            public function __toString(): string
            {
                return 'tenant-123';
            }
        };
        $user = (object) ['tenant_id' => $stringable];
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public function test_authorize_skips_blank_tenant_uuid_for_tenant_id()
    {
        $user = (object) ['tenant_uuid' => '', 'tenant_id' => 'tenant-123'];
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        $this->authorizeAttachmentAccess($entity, $attachment, $user);
        $this->assertTrue(true);
    }

    public static function blankOverriddenTenantIds(): array
    {
        $stringable = fn (string $v) => new class($v) implements \Stringable
        {
            public function __construct(private string $v) {}

            public function __toString(): string
            {
                return $this->v;
            }
        };

        return [
            'empty string' => [''],
            'whitespace' => ['  '],
            'empty stringable' => [$stringable('')],
            'whitespace stringable' => [$stringable('  ')],
        ];
    }

    /**
     * @dataProvider blankOverriddenTenantIds
     */
    #[DataProvider('blankOverriddenTenantIds')]
    public function test_authorize_refuses_overrides_that_return_blank_tenant_ids(mixed $tenantId)
    {
        $controller = new class($tenantId)
        {
            use ManagesAttachments { authorizeAttachmentAccess as public; }

            public function __construct(private mixed $tenantId) {}

            protected function attachmentUserTenantId($user): mixed
            {
                return $this->tenantId;
            }

            protected function attachmentEntityTenantId($entity): mixed
            {
                return $this->tenantId;
            }
        };
        $entity = $this->createTestEntityWithTenant('tenant-123');
        $attachment = (object) ['id' => 1];

        $this->expectException(AuthorizationException::class);
        $this->expectExceptionMessage('Unauthorized access to attachment');

        $controller->authorizeAttachmentAccess($entity, $attachment, (object) ['tenant_uuid' => 'tenant-123']);
    }

    public function test_upload_success_response_structure()
    {
        $attachments = [
            $this->createTestAttachment(1),
            $this->createTestAttachment(2),
        ];

        $response = $this->uploadSuccessResponse($attachments, 2);

        $this->assertEquals(201, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);

        $this->assertArrayHasKey('data', $data);
        $this->assertArrayHasKey('attachments', $data['data']);
        $this->assertCount(2, $data['data']['attachments']);
        $this->assertEquals(201, $data['meta']['code']);
        $this->assertStringContainsString('2 attachment(s) uploaded successfully', $data['data']['message']);
    }

    public function test_delete_attachment_response_structure()
    {
        $response = $this->deleteAttachmentResponse();

        $this->assertEquals(200, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);

        $this->assertEquals('Attachment deleted successfully.', $data['meta']['message']);
        $this->assertEquals(200, $data['meta']['code']);
    }

    public function test_error_response_structure()
    {
        $response = $this->attachmentErrorResponse('Test error message', 400);

        $this->assertEquals(400, $response->getStatusCode());
        $data = json_decode($response->getContent(), true);

        // JSON:API error format
        $this->assertArrayHasKey('errors', $data);
        $this->assertCount(1, $data['errors']);
        $this->assertEquals('Test error message', $data['errors'][0]['detail']);
        $this->assertEquals('400', $data['errors'][0]['status']);
    }

    // Helper methods
    private function createTestEntity()
    {
        $entity = new class extends Model
        {
            public $attachments;

            public function __construct()
            {
                parent::__construct();
                $this->attachments = new Collection([
                    (object) [
                        'id' => 1,
                        'uuid' => 'uuid-1',
                        'file_name' => 'file1.jpg',
                        'file_size' => 1024,
                        'type' => 'image',
                        'bucket_path' => 'path/file1.jpg',
                        'created_at' => now(),
                    ],
                    (object) [
                        'id' => 2,
                        'uuid' => 'uuid-2',
                        'file_name' => 'file2.pdf',
                        'file_size' => 2048,
                        'type' => 'document',
                        'bucket_path' => 'path/file2.pdf',
                        'created_at' => now(),
                    ],
                ]);
            }
        };

        return $entity;
    }

    private function createTestEntityWithTenant(?string $tenantId)
    {
        return new class($tenantId)
        {
            public $attachments;

            public $tenant_uuid;

            public $tenant_id;

            public function __construct(?string $tenantId)
            {
                $this->tenant_uuid = $tenantId;
                $this->attachments = new Collection([
                    (object) ['id' => 1],
                ]);
            }
        };
    }

    private function createTestAttachment(int $id = 1)
    {
        return (object) [
            'id' => $id,
            'uuid' => "uuid-{$id}",
            'file_name' => "file{$id}.jpg",
            'file_size' => 1024,
            'type' => 'image',
            'bucket_path' => "path/file{$id}.jpg",
        ];
    }
}

class TestAuthUser implements Authenticatable
{
    public $tenant_uuid;

    public function __construct(array $attributes)
    {
        $this->tenant_uuid = $attributes['tenant_uuid'] ?? null;
    }

    public function getAuthIdentifierName()
    {
        return 'id';
    }

    public function getAuthIdentifier()
    {
        return 1;
    }

    public function getAuthPassword()
    {
        return '';
    }

    public function getAuthPasswordName()
    {
        return 'password';
    }

    public function getRememberToken()
    {
        return '';
    }

    public function setRememberToken($value) {}

    public function getRememberTokenName()
    {
        return '';
    }
}
