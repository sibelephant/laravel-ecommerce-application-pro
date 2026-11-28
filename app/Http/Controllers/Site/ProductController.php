<?php

namespace App\Http\Controllers\Site;

use App\Models\Product;
use Illuminate\Http\Request;
use App\Contracts\ProductContract;
use App\Http\Controllers\Controller;
use App\Contracts\AttributeContract;
use Illuminate\Support\Str;
use App\Services\CartService;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    protected $productRepository;

    protected $attributeRepository;

    protected $cart;

    public function __construct(
        ProductContract $productRepository,
        AttributeContract $attributeRepository,
        CartService $cart
    ) {
        $this->productRepository = $productRepository;
        $this->attributeRepository = $attributeRepository;
        $this->cart = $cart;
    }

    public function show($slug)
    {
        $product = $this->productRepository->findProductBySlug($slug);
        $attributes = $this->attributeRepository->listAttributes();

        return view('site.pages.product', compact('product', 'attributes'));
    }

    public function addToCart(Request $request)
    {
        $validated = $request->validate([
            'productId' => ['required', 'integer', 'exists:products,id'],
            'qty' => ['required', 'integer', 'min:1'],
            'attributes' => ['sometimes', 'array'],
            'attributes.*' => ['required', 'integer'],
        ]);
        $product = Product::with('attributes.attribute')
            ->where('status', true)
            ->findOrFail($validated['productId']);
        $cartItems = $this->cart->getContent();
        $quantityInCart = $cartItems
            ->where('productId', $product->id)
            ->sum('quantity');
        $quantity = (int) $validated['qty'];

        if ($quantityInCart + $quantity > $product->quantity) {
            throw ValidationException::withMessages([
                'qty' => 'The requested quantity is not available in stock.',
            ]);
        }

        $selectedAttributes = $validated['attributes'] ?? [];
        $productAttributes = $product->attributes->keyBy('id');
        $displayAttributes = [];
        $attributeIds = [];
        $optionPrice = 0;

        foreach ($product->attributes->groupBy('attribute_id') as $attributeId => $choices) {
            $selectedId = $selectedAttributes[$attributeId] ?? null;

            if ($selectedId === null || !$productAttributes->has($selectedId)) {
                throw ValidationException::withMessages([
                    'attributes.'.$attributeId => 'Please select a valid product option.',
                ]);
            }

            $choice = $productAttributes->get($selectedId);
            $optionQuantityInCart = $cartItems
                ->filter(fn ($item) => $item->productId === (int) $product->id
                    && (int) ($item->attributeIds[(int) $attributeId] ?? 0) === (int) $choice->id)
                ->sum('quantity');
            if ((int) $choice->attribute_id !== (int) $attributeId
                || $optionQuantityInCart + $quantity > (int) $choice->quantity) {
                throw ValidationException::withMessages([
                    'attributes.'.$attributeId => 'The selected option is not available in that quantity.',
                ]);
            }

            $displayAttributes[$choice->attribute->name] = $choice->value;
            $attributeIds[(int) $attributeId] = (int) $choice->id;
            $optionPrice += (float) ($choice->price ?? 0);
        }

        $basePrice = (float) ($product->sale_price > 0 ? $product->sale_price : $product->price);
        $unitPrice = round($basePrice + $optionPrice, 2);

        $this->cart->add(
            (string) Str::uuid(),
            (int) $product->id,
            $product->name,
            $unitPrice,
            $quantity,
            $displayAttributes,
            $attributeIds
        );

        return redirect()->back()->with('message', 'Item added to cart successfully.');
    }
}
