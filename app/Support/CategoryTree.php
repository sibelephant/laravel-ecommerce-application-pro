<?php

namespace App\Support;

use Illuminate\Support\Collection;

class CategoryTree
{
    public static function nest(Collection $categories): Collection
    {
        $children = $categories->groupBy('parent_id');
        $build = function ($parentId, array $path = []) use (&$build, $children): Collection {
            return $children->get($parentId, collect())
                ->filter(fn ($category) => !in_array($category->getKey(), $path, true))
                ->map(function ($category) use (&$build, $path) {
                    $category->setRelation(
                        'items',
                        $build($category->getKey(), [...$path, $category->getKey()])
                    );

                    return $category;
                });
        };

        return $build(null);
    }

    public static function flatten(Collection $roots, string $indent = '|–– '): Collection
    {
        $flattened = collect();
        $visit = function (Collection $categories, int $depth = 0) use (&$visit, $flattened, $indent): void {
            foreach ($categories as $category) {
                $flattened->put($category->getKey(), str_repeat($indent, $depth).$category->name);
                $visit($category->items, $depth + 1);
            }
        };

        $visit($roots);

        return $flattened;
    }
}
