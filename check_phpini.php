<?php
echo "PHP Version: " . phpversion() . "<br>";
echo "Configuration File (php.ini) Path: " . php_ini_loaded_file() . "<br>";
echo "Loaded Configuration Files: " . php_ini_scanned_dir() . "<br><br>";

if (function_exists('curl_init')) {
  echo "✅ cURL is enabled";
} else {
  echo "❌ cURL is NOT enabled";
}

echo "<hr>";
phpinfo();
