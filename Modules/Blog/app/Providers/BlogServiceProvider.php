<?php

namespace Modules\Blog\Providers;

use Modules\Blog\Services\BlogSeoAdapter;
use Modules\Shared\Contracts\PublicBlogMetaContract;
use Nwidart\Modules\Support\ModuleServiceProvider;

class BlogServiceProvider extends ModuleServiceProvider
{
    protected string $name = 'Blog';

    protected string $nameLower = 'blog';

    protected array $providers = [
        RouteServiceProvider::class,
    ];

    public function register(): void
    {
        parent::register();

        $this->app->singleton(PublicBlogMetaContract::class, BlogSeoAdapter::class);
    }

    public function boot(): void
    {
        parent::boot();

        $this->loadMigrationsFrom(module_path($this->name, 'database/migrations'));
    }
}
