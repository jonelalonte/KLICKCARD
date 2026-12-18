<?php

echo "PHP Version: " . PHP_VERSION . "<br>";
echo "PHP INI: " . php_ini_loaded_file() . "<br>";
echo "PHP SAPI: " . PHP_SAPI . "<br>";

echo extension_loaded('curl')
    ? "SUCCESS: CURL ENABLED"
    : "ERROR: CURL DISABLED";

?>