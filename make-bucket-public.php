<?php
require 'vendor/autoload.php';

use Aws\S3\S3Client;

$credentials = [
    'key'    => '00510afb0183e570000000001',
    'secret' => 'K005z5FrxiSSPVkR8k1j7pist5O73+U',
];

$client = new S3Client([
    'version'     => 'latest',
    'region'      => 'us-east-005',
    'endpoint'    => 'https://s3.us-east-005.backblazeb2.com',
    'credentials' => $credentials,
    'use_path_style_endpoint' => true,
]);

try {
    echo "Updating bucket ACL for 'NioxPlay' to 'public-read'...\n";
    $client->putBucketAcl([
        'Bucket' => 'NioxPlay',
        'ACL'    => 'public-read',
    ]);
    echo "Success! Bucket is now public-read.\n";
} catch (\Exception $e) {
    echo "Error updating ACL: " . $e->getMessage() . "\n";
}
