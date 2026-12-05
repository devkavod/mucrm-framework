<?php

require '../vendor/autoload.php';

$scheduler = new \MUCRM\engine\queue\scheduler();

$scheduler->run();
