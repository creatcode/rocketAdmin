<?php

namespace app\admin\command;

use app\admin\command\traits\CheckAddon;
use creatcode\easyaddons\addons\command\AddonCommand;

class Addon extends AddonCommand
{
    use CheckAddon;
}
