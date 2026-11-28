<?php

namespace App\Providers;

use App\Models\Category;
use App\Support\CategoryTree;
use App\Services\CartService;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class ViewComposerServiceProvider extends ServiceProvider
{
    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        View::composer('site.partials.nav', function ($view) {
            $categories = Category::orderByDesc('name')->get();
            $view->with('categories', CategoryTree::nest($categories));
        });
        View::composer('site.partials.header', function ($view) {
            $view->with('cartCount', app(CartService::class)->getContent()->count());
        });
    }
}
