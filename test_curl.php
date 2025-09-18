<?php
echo "PHP Version: " . phpversion() . "<br>";

if (function_exists('curl_init')) {
    echo "✅ cURL is enabled<br>";
    
    // Test curl
    $ch = curl_init();
    curl_setopt($ch, CURLOPT_URL, "https://httpbin.org/get");
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $result = curl_exec($ch);
    
    if ($result) {
        echo "✅ cURL test successful<br>";
        echo "Response: " . substr($result, 0, 100) . "...<br>";
    } else {
        echo "❌ cURL test failed: " . curl_error($ch) . "<br>";
    }
    curl_close($ch);
} else {
    echo "❌ cURL is NOT enabled<br>";
}

echo "<br>Loaded extensions:<br>";
print_r(get_loaded_extensions());
?>