<?php

namespace Tests\Feature;

use App\Exceptions\ClerkOriginRejected;
use App\Exceptions\ClerkWebhookRejected;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\User;
use App\Repositories\ClerkUserRepository;
use Illuminate\Database\QueryException;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use League\Flysystem\UnableToDeleteFile;
use Tests\TestCase;

/**
 * الأعطال يلي كانت بتصير بصمت ولازم توصل لـ Sentry (عبر report()).
 *
 * رفض التوكن بسبب الدومين مغطّى بـ ClerkMultiIssuerTest، لأن بده توقيع حقيقي.
 */
class ErrorReportingTest extends TestCase
{
    use RefreshDatabase;

    private const SVIX_HEADERS = [
        'svix-id' => 'msg_test',
        'svix-timestamp' => '1700000000',
        'svix-signature' => 'v1,bm90LWEtcmVhbC1zaWduYXR1cmU=',
    ];

    public function test_a_bad_webhook_signature_is_reported_once_an_hour(): void
    {
        Exceptions::fake();
        Config::set('services.clerk.webhook_secret', 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw');

        foreach (range(1, 3) as $_) {
            $this->postJson('/api/webhooks/clerk', ['type' => 'user.created'], self::SVIX_HEADERS)
                ->assertStatus(400);
        }

        Exceptions::assertReportedCount(1);
        Exceptions::assertReported(ClerkWebhookRejected::class);

        $this->travel(61)->minutes();
        $this->postJson('/api/webhooks/clerk', ['type' => 'user.created'], self::SVIX_HEADERS);

        Exceptions::assertReportedCount(2);
    }

    public function test_a_request_without_svix_headers_is_not_reported(): void
    {
        Exceptions::fake();

        $this->postJson('/api/webhooks/clerk', ['type' => 'user.created'])->assertStatus(400);

        Exceptions::assertNothingReported();
    }

    public function test_different_rejected_origins_are_reported_separately(): void
    {
        Exceptions::fake();

        report(new ClerkOriginRejected('https://a.example.com'));
        report(new ClerkOriginRejected('https://a.example.com'));
        report(new ClerkOriginRejected('https://b.example.com'));

        Exceptions::assertReportedCount(2);
    }

    public function test_a_failed_cloudinary_delete_is_reported_and_the_request_still_succeeds(): void
    {
        Exceptions::fake();

        $adapter = new class(storage_path('framework/testing')) extends LocalFilesystemAdapter
        {
            public function delete(string $path): void
            {
                throw UnableToDeleteFile::atLocation($path, 'Cloudinary is down');
            }
        };

        // إعدادات الـ disk الحقيقية، حتى التست يوقع لو انشال 'report'.
        Storage::set('cloudinary', new FilesystemAdapter(
            new Filesystem($adapter), $adapter, config('filesystems.disks.cloudinary')
        ));

        $product = Product::factory()->create();
        $image = ProductImage::factory()->create(['product_id' => $product->id]);

        $this->actingAs(User::factory()->manager()->create(), 'clerk')
            ->deleteJson("/api/products/{$product->slug}/images/{$image->id}")
            ->assertSuccessful();

        Exceptions::assertReported(UnableToDeleteFile::class);
        $this->assertModelMissing($image);
    }

    public function test_a_failed_user_insert_surfaces_the_real_error(): void
    {
        User::creating(fn () => throw new QueryException('sqlite', 'insert into users', [], new \PDOException('no such column: role')));

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('no such column: role');

        app(ClerkUserRepository::class)->resolve('user_new', 'new@example.com', 'New User');
    }

    public function test_a_concurrent_user_insert_still_returns_the_other_row(): void
    {
        // الطلب التاني سبقنا وأدخل الصف بين البحث والإدخال.
        User::creating(function (User $user) {
            if ($user->clerk_id === 'user_race') {
                User::withoutEvents(fn () => User::factory()->create([
                    'clerk_id' => 'user_race',
                    'email' => 'race@example.com',
                ]));
            }
        });

        $user = app(ClerkUserRepository::class)->resolve('user_race', 'race@example.com', 'Race');

        $this->assertSame('user_race', $user->clerk_id);
        $this->assertDatabaseCount('users', 1);
    }
}
