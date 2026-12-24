<?php
namespace Wallee\Migrations;

use Wallee\Models\ExpressCheckoutSession;
use Plenty\Modules\Plugin\DataBase\Contracts\Migrate;

class CreateExpressCheckoutSessionTable
{

    /**
     *
     * @param Migrate $migrate
     */
    public function run(Migrate $migrate)
    {
        $migrate->createTable(ExpressCheckoutSession::class);
    }
}
