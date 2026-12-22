<?php

namespace Modules\UserDrive\Providers;

use Illuminate\Support\ServiceProvider;

define('USER_DRIVE', 'userdrive');

class UserDriveServiceProvider extends ServiceProvider
{
    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../Http/routes.php');
        $this->loadViewsFrom(__DIR__ . '/../Resources/views', 'userdrive');
        $this->registerHooks();
    }

    public function registerHooks()
    {
        \Eventy::addAction('menu.manage.after_mailboxes', function () {
            if (auth()->check()) {
                $active = request()->is('manage/my-storage*') ? 'class="active"' : '';
                echo '<li ' . $active . '><a href="' . route('userdrive.index') . '">' . __('My Storage') . '</a></li>';
            }
        });
    }

    public function register()
    {
        //
    }
}
