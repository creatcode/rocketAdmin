<?php

namespace app\admin\tenantcommand;

use app\admin\command\traits\CheckAddon;
use creatcode\easyaddons\addons\command\TenantAddonCommand;

class Addon extends TenantAddonCommand
{
    use CheckAddon;
}
