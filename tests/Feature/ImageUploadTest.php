<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Brand;
use App\Models\Product;
use App\Models\ProductImage;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImageUploadTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_upload_rejects_non_images_and_stores_a_generated_filename(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        $product = $this->product();

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.products.images.upload'), [
                'product_id' => $product->id,
                'image' => UploadedFile::fake()->createWithContent('payload.jpg', '<?php echo "unsafe"; ?>'),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.products.images.upload'), [
                'product_id' => $product->id,
                'image' => UploadedFile::fake()->createWithContent('payload.php', $this->pngContent()),
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('image');

        $this->actingAs($admin, 'admin')
            ->postJson(route('admin.products.images.upload'), [
                'product_id' => $product->id,
                'image' => UploadedFile::fake()->createWithContent('product.png', $this->pngContent()),
            ])
            ->assertOk();

        $path = ProductImage::firstOrFail()->full;
        Storage::disk('public')->assertExists($path);
        $this->assertNotSame('product.png', basename($path));
        $this->assertSame('png', pathinfo($path, PATHINFO_EXTENSION));
    }

    public function test_setting_upload_requires_an_image_signature_and_valid_extension(): void
    {
        Storage::fake('public');
        $admin = $this->admin();
        Setting::create(['key' => 'site_logo', 'value' => null]);

        $this->actingAs($admin, 'admin')
            ->from('/admin/settings')
            ->post('/admin/settings', [
                'site_logo' => UploadedFile::fake()->createWithContent('logo.jpg', 'not an image'),
            ])
            ->assertSessionHasErrors('site_logo');

        $this->actingAs($admin, 'admin')
            ->from('/admin/settings')
            ->post('/admin/settings', [
                'site_logo' => UploadedFile::fake()->createWithContent('logo.png', $this->pngContent()),
            ])
            ->assertRedirect();

        $storedPath = Setting::where('key', 'site_logo')->value('value');
        Storage::disk('public')->assertExists($storedPath);
        $this->assertSame('png', pathinfo($storedPath, PATHINFO_EXTENSION));
    }

    public function test_brand_logo_uploads_use_their_own_validated_input_name(): void
    {
        $this->actingAs($this->admin(), 'admin')
            ->from('/admin/brands/create')
            ->post(route('admin.brands.store'), [
                'name' => 'Unsafe Brand',
                'logo' => UploadedFile::fake()->createWithContent('logo.jpg', 'not an image'),
            ])
            ->assertSessionHasErrors('logo');

        $this->assertDatabaseCount('brands', 0);
    }

    private function pngContent(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR4nGNgYAAAAAMAASsJTYQAAAAASUVORK5CYII=');
    }

    private function admin(): Admin
    {
        return Admin::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => 'password',
        ]);
    }

    private function product(): Product
    {
        $brand = Brand::create(['name' => 'Example Brand', 'slug' => 'example-brand']);

        return Product::create([
            'brand_id' => $brand->id,
            'sku' => 'SKU-'.uniqid(),
            'name' => 'Example Product',
            'slug' => 'example-product-'.uniqid(),
            'quantity' => 5,
            'price' => '10.00',
            'status' => true,
        ]);
    }
}
