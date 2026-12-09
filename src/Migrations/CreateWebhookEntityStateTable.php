<?php
namespace Wallee\Migrations;

use Wallee\Models\WebhookEntityState;
use Plenty\Modules\Plugin\DataBase\Contracts\Migrate;

class CreateWebhookEntityStateTable
{

    /**
     *
     * @param Migrate $migrate
     */
    public function run(Migrate $migrate)
    {
        $migrate->createTable(WebhookEntityState::class);
    }
}
