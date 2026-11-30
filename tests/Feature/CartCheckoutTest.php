<?php

namespace Tests\Feature;

use App\Models\Brand;
use App\Models\Attribute;
use App\Models\Order;
use App\Models\Product;
use App\Models\ProductAttribute;
use App\Models\User;
use App\Services\PayPalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class CartCheckoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_add_to_cart_uses_the_stored_price_and_rejects_excess_quantity(): void
    {
        $product = $this->product(quantity: 3, price: '59.99', salePrice: '42.50');

        $this->from('/product/'.$product->slug)
            ->post(route('product.add.cart'), [
                'productId' => $product->id,
                'qty' => 2,
                'price' => '0.01',
            ])
            ->assertRedirect('/product/'.$product->slug);

        $item = array_values(session('cart.items'))[0];
        $this->assertSame((int) $product->id, $item['product_id']);
        $this->assertSame(42.5, $item['price']);
        $this->assertSame(2, $item['quantity']);

        $this->from('/product/'.$product->slug)
            ->post(route('product.add.cart'), [
                'productId' => $product->id,
                'qty' => 2,
                'price' => '0.01',
            ])
            ->assertSessionHasErrors('qty');
    }

    public function test_checkout_requires_billing_data_and_persists_items_by_product_id(): void
    {
        $user = User::factory()->create();
        $product = $this->product(quantity: 3, price: '59.99', salePrice: '42.50');

        $this->actingAs($user)
            ->post(route('product.add.cart'), [
                'productId' => $product->id,
                'qty' => 2,
                'price' => '0.01',
            ])
            ->assertRedirect();

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('createOrder')->once()->andReturn([
                'id' => 'PAYPAL-ORDER-1',
                'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow',
            ]);
        });

        $this->actingAs($user)
            ->get(route('checkout.index'))
            ->assertOk();
        $checkoutKey = session('cart.checkout_key');

        $this->actingAs($user)
            ->from('/checkout')
            ->post(route('checkout.place.order'), ['checkout_key' => $checkoutKey])
            ->assertSessionHasErrors(['first_name', 'last_name', 'address']);

        $billing = [
            'checkout_key' => $checkoutKey,
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'United Kingdom',
            'post_code' => 'AB1 2CD',
            'phone_number' => '020 0000 0000',
            'notes' => '',
        ];

        $this->post(route('checkout.place.order'), $billing)
            ->assertRedirect('https://www.sandbox.paypal.com/checkoutnow');

        $order = Order::with('items')->firstOrFail();
        $this->assertSame($user->id, $order->user_id);
        $this->assertSame('PAYPAL-ORDER-1', $order->paypal_order_id);
        $this->assertSame(85.0, (float) $order->grand_total);
        $this->assertSame(2, $order->item_count);
        $this->assertSame($product->id, $order->items->first()->product_id);
        $this->assertSame(85.0, (float) $order->items->first()->price);
    }

    public function test_repeated_checkout_submission_reuses_the_same_order(): void
    {
        $user = User::factory()->create();
        $product = $this->product(quantity: 3, price: '10.00', salePrice: '10.00');
        $this->actingAs($user)->post(route('product.add.cart'), [
            'productId' => $product->id,
            'qty' => 1,
        ])->assertRedirect();
        $this->get(route('checkout.index'))->assertOk();
        $checkoutKey = session('cart.checkout_key');

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('createOrder')->twice()->andReturn([
                'id' => 'PAYPAL-IDEMPOTENT-ORDER',
                'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow',
            ]);
        });

        $billing = [
            'checkout_key' => $checkoutKey,
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'United Kingdom',
            'post_code' => 'AB1 2CD',
            'phone_number' => '020 0000 0000',
        ];

        $this->post(route('checkout.place.order'), $billing)
            ->assertRedirect('https://www.sandbox.paypal.com/checkoutnow');
        $this->post(route('checkout.place.order'), $billing)
            ->assertRedirect('https://www.sandbox.paypal.com/checkoutnow');

        $this->assertDatabaseCount('orders', 1);
        $this->assertDatabaseCount('order_items', 1);
        $this->assertDatabaseHas('orders', [
            'checkout_key' => $checkoutKey,
            'paypal_order_id' => 'PAYPAL-IDEMPOTENT-ORDER',
        ]);
    }

    public function test_empty_cart_cannot_create_an_order(): void
    {
        $this->actingAs(User::factory()->create())
            ->post(route('checkout.place.order'), [
                'checkout_key' => (string) Str::uuid(),
                'first_name' => 'Casey',
                'last_name' => 'Customer',
                'address' => '1 Example Street',
                'city' => 'London',
                'country' => 'United Kingdom',
                'post_code' => 'AB1 2CD',
                'phone_number' => '020 0000 0000',
            ])
            ->assertRedirect(route('checkout.cart'));

        $this->assertDatabaseCount('orders', 0);
    }

    public function test_checkout_rechecks_stock_and_rolls_back_order_creation(): void
    {
        $user = User::factory()->create();
        $product = $this->product(quantity: 3, price: '59.99', salePrice: '42.50');
        $this->actingAs($user)->post(route('product.add.cart'), [
            'productId' => $product->id,
            'qty' => 2,
            'price' => '0.01',
        ])->assertRedirect();
        $this->actingAs($user)->get(route('checkout.index'))->assertOk();
        $checkoutKey = session('cart.checkout_key');
        $product->update(['quantity' => 1]);

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldNotReceive('createOrder');
        });

        $this->actingAs($user)
            ->post(route('checkout.place.order'), [
                'checkout_key' => $checkoutKey,
                'first_name' => 'Casey',
                'last_name' => 'Customer',
                'address' => '1 Example Street',
                'city' => 'London',
                'country' => 'United Kingdom',
                'post_code' => 'AB1 2CD',
                'phone_number' => '020 0000 0000',
            ])
            ->assertSessionHasErrors('cart');

        $this->assertDatabaseCount('orders', 0);
        $this->assertDatabaseCount('order_items', 0);
    }

    public function test_checkout_page_redirects_when_the_cart_is_empty(): void
    {
        $this->actingAs(User::factory()->create())
            ->get(route('checkout.index'))
            ->assertRedirect(route('checkout.cart'));
    }

    public function test_checkout_requotes_catalog_changes_before_creating_an_order(): void
    {
        $user = User::factory()->create();
        $product = $this->product(quantity: 5, price: '59.99', salePrice: '42.50');
        $this->actingAs($user)->post(route('product.add.cart'), [
            'productId' => $product->id,
            'qty' => 2,
            'price' => '0.01',
        ])->assertRedirect();
        $product->update(['sale_price' => '12.00']);

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('createOrder')->once()->andReturn([
                'id' => 'PAYPAL-REQUOTE-ORDER',
                'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow',
            ]);
        });

        $this->actingAs($user)
            ->get(route('checkout.index'))
            ->assertOk()
            ->assertSee('24.00');

        $product->update(['sale_price' => '15.00']);
        $billing = [
            'checkout_key' => session('cart.checkout_key'),
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'United Kingdom',
            'post_code' => 'AB1 2CD',
            'phone_number' => '020 0000 0000',
        ];

        $this->post(route('checkout.place.order'), $billing)
            ->assertSessionHasErrors('cart');
        $this->assertDatabaseCount('orders', 0);

        $this->get(route('checkout.index'))->assertOk()->assertSee('30.00');
        $billing['checkout_key'] = session('cart.checkout_key');
        $this->post(route('checkout.place.order'), $billing)
            ->assertRedirect('https://www.sandbox.paypal.com/checkoutnow');

        $this->assertSame(30.0, (float) Order::firstOrFail()->grand_total);
    }

    public function test_product_options_are_loaded_and_priced_from_the_database(): void
    {
        $product = $this->product(quantity: 3, price: '59.99', salePrice: '42.50');
        $attribute = Attribute::create([
            'code' => 'color',
            'name' => 'Color',
            'frontend_type' => 'select',
        ]);
        $option = ProductAttribute::create([
            'attribute_id' => $attribute->id,
            'product_id' => $product->id,
            'value' => 'Blue',
            'price' => '5.00',
            'quantity' => 3,
        ]);

        $this->get(route('product.show', $product->slug))
            ->assertOk()
            ->assertSee('name="attributes['.$attribute->id.']"', false);

        $this->post(route('product.add.cart'), [
            'productId' => $product->id,
            'qty' => 2,
            'price' => '0.01',
            'attributes' => [$attribute->id => $option->id],
        ])->assertRedirect();

        $item = array_values(session('cart.items'))[0];
        $this->assertSame(47.5, $item['price']);
        $this->assertSame([$attribute->id => $option->id], $item['attribute_ids']);
    }

    public function test_stock_is_checked_per_selected_option_and_for_the_whole_product(): void
    {
        $user = User::factory()->create();
        $product = $this->product(quantity: 5, price: '10.00', salePrice: '10.00');
        $attribute = Attribute::create([
            'code' => 'finish',
            'name' => 'Finish',
            'frontend_type' => 'select',
        ]);
        $matte = ProductAttribute::create([
            'attribute_id' => $attribute->id,
            'product_id' => $product->id,
            'value' => 'Matte',
            'price' => '0.00',
            'quantity' => 2,
        ]);
        $gloss = ProductAttribute::create([
            'attribute_id' => $attribute->id,
            'product_id' => $product->id,
            'value' => 'Gloss',
            'price' => '0.00',
            'quantity' => 2,
        ]);

        foreach ([$matte, $gloss] as $option) {
            $this->actingAs($user)->post(route('product.add.cart'), [
                'productId' => $product->id,
                'qty' => 2,
                'attributes' => [$attribute->id => $option->id],
            ])->assertRedirect();
        }

        $this->assertCount(2, session('cart.items'));
        $this->actingAs($user)->get(route('checkout.index'))->assertOk();

        $this->mock(PayPalService::class, function ($mock): void {
            $mock->shouldReceive('createOrder')->once()->andReturn([
                'id' => 'PAYPAL-VARIANT-ORDER',
                'approval_url' => 'https://www.sandbox.paypal.com/checkoutnow',
            ]);
        });

        $this->actingAs($user)->post(route('checkout.place.order'), [
            'checkout_key' => session('cart.checkout_key'),
            'first_name' => 'Casey',
            'last_name' => 'Customer',
            'address' => '1 Example Street',
            'city' => 'London',
            'country' => 'United Kingdom',
            'post_code' => 'AB1 2CD',
            'phone_number' => '020 0000 0000',
        ])->assertRedirect('https://www.sandbox.paypal.com/checkoutnow');

        $order = Order::with('items')->firstOrFail();
        $this->assertSame(40.0, (float) $order->grand_total);
        $this->assertCount(2, $order->items);
    }

    private function product(int $quantity, string $price, string $salePrice): Product
    {
        $brand = Brand::create(['name' => 'Example Brand', 'slug' => 'example-brand']);

        return Product::create([
            'brand_id' => $brand->id,
            'sku' => 'SKU-'.uniqid(),
            'name' => 'Example Product',
            'slug' => 'example-product-'.uniqid(),
            'quantity' => $quantity,
            'price' => $price,
            'sale_price' => $salePrice,
            'status' => true,
        ]);
    }
}
