<?php
namespace AppEHR\Providers;

use AppEHR\Interfaces\EHRRepositoryInterface;
use AppEHR\MessageSender;
use AppEHR\Repositories\EHRRepository ;
use Illuminate\Support\ServiceProvider;
use AppEHR\Http\Middleware\CheckValidityOfEHRID ;
use Database\Seeders\DatabaseSeeder;
use AppEHR\Database\Seeders\PatientsEHRDocumentSeeder;

class EhrServiceProvider extends ServiceProvider
{
    public function register()
    {
        /** To use MYSQL database we bind EHRRepository::class
        If in the future, you decide to use a new type of database which Laravel does not support that
        You can change EHRRepository::class to your DesiredRepositoryName::class here via Repository Pattern Strategy that we have used in this Module **/
        app()->bind(EHRRepositoryInterface::class,EHRRepository::class);
        app()->singleton(MessageSender::class);
        // $this->app()->make(Factory::class)->load(PatientsEHRDocumentFactory::class);
        // Add the PatientsEHRDocumentSeeder::class to $seeders array variable as third(3) key in the DatabaseSeeder class
        array_splice(DatabaseSeeder::$seeders,3,0,[PatientsEHRDocumentSeeder::class]);
    }

    /** All the listeners should be written in boot() function,
    It's better to write it in EventServiceProvider of that specific module **/
    public function boot()
    {
        $this->loadRoutesFrom(base_path('AppEHR/src/Routes/web.php'));
        $this->loadMigrationsFrom(base_path('AppEHR/src/Database/Migrations'));
        $this->loadViewsFrom(base_path('AppEHR/src/Views'),'EHR');
        // Define a new middleware specifically for EHR Module (you should remove it from Kernel.php if it exists there)
        app('router')->aliasMiddleware('CheckValidityOfEHRID',CheckValidityOfEHRID::class);
    }
}