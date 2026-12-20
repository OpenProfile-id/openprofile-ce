<?php

declare(strict_types=1);

namespace App\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** A classic Generic pass, signed locally; no APNs/update service in phase one. */
final class AppleWalletPass
{
    public function __construct(
        private readonly WalletPassConfig $config,
        #[Autowire(param: 'kernel.project_dir')] private readonly string $projectDir,
    ) {}

    public function document(array $card, string $passTypeId, string $teamId): array
    {
        $secondary = [];
        if ($card['role'] !== '') $secondary[] = ['key' => 'role', 'label' => 'ROLE', 'value' => $card['role']];
        if ($card['company'] !== '') $secondary[] = ['key' => 'company', 'label' => 'ORGANIZATION', 'value' => $card['company']];
        // Keep the QR destination permanent and display the shorter address if supplied.
        $profileUrl = $card['profileUrl'] ?? $card['url'];
        $barcode = ['format' => 'PKBarcodeFormatQR', 'message' => $card['url'], 'messageEncoding' => 'utf-8',
            'altText' => preg_replace('~^https?://~i', '', $profileUrl)];
        $backFields = [['key' => 'profileUrl', 'label' => 'Open profile', 'value' => $profileUrl,
            'dataDetectorTypes' => ['PKDataDetectorTypeLink']]];
        if ($profileUrl !== $card['url']) {
            $backFields[] = ['key' => 'url', 'label' => 'Permanent profile link', 'value' => $card['url'],
                'dataDetectorTypes' => ['PKDataDetectorTypeLink']];
        }
        $backFields[] = ['key' => 'snapshot', 'label' => 'About this pass', 'value' => 'This pass is a snapshot. Scan the code for the current public profile.'];
        return [
            'formatVersion' => 1, 'passTypeIdentifier' => $passTypeId, 'teamIdentifier' => $teamId,
            'serialNumber' => $card['id'], 'organizationName' => $card['brand'],
            'description' => 'OpenProfile business card', 'logoText' => $card['brand'],
            'foregroundColor' => 'rgb(255, 255, 255)', 'backgroundColor' => 'rgb(36, 36, 34)', 'labelColor' => 'rgb(204, 204, 204)',
            'generic' => [
                'primaryFields' => [['key' => 'name', 'label' => 'PROFILE', 'value' => $card['name']]],
                'secondaryFields' => $secondary,
                'backFields' => $backFields,
            ],
            'barcodes' => [$barcode],
        ];
    }

    /** Returns the actual signed ZIP bytes, with no private files in the package. */
    public function issue(array $card): string
    {
        $config = $this->config->apple();
        $bundle = @file_get_contents($config['certificate']);
        if ($bundle === false || !@openssl_pkcs12_read($bundle, $credentials, $config['password'])) throw new \RuntimeException('Apple signing certificate could not be opened.');
        $cert = @openssl_x509_read($credentials['cert'] ?? '');
        $key = @openssl_pkey_get_private($credentials['pkey'] ?? '');
        $intermediate = @openssl_x509_read((string) @file_get_contents($config['wwdr']));
        $info = $cert === false ? false : openssl_x509_parse($cert);
        $issuerInfo = $intermediate === false ? false : openssl_x509_parse($intermediate);
        if ($cert === false || $key === false || $intermediate === false || !is_array($info) || !is_array($issuerInfo)
            || ($info['subject']['UID'] ?? null) !== $config['passTypeId'] || ($info['subject']['OU'] ?? null) !== $config['teamId']
            || ($info['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($info['validTo_time_t'] ?? 0) <= time()
            || ($issuerInfo['validFrom_time_t'] ?? PHP_INT_MAX) > time() || ($issuerInfo['validTo_time_t'] ?? 0) <= time()
            || !openssl_x509_check_private_key($cert, $key) || @openssl_x509_verify($cert, $intermediate) !== 1) {
            throw new \RuntimeException('Apple signing certificate, identifiers or intermediate are invalid.');
        }
        $files = ['pass.json' => json_encode($this->document($card, $config['passTypeId'], $config['teamId']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)];
        foreach (['icon.png', 'icon@2x.png', 'icon@3x.png', 'logo.png', 'logo@2x.png', 'logo@3x.png'] as $name) {
            $bytes = @file_get_contents($this->projectDir.'/public/assets/wallet-pass/'.$name);
            if ($bytes === false || $bytes === '') throw new \RuntimeException('Apple Wallet artwork is missing.');
            $files[$name] = $bytes;
        }
        $files['manifest.json'] = json_encode(array_map('sha1', $files), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $dir = sys_get_temp_dir().'/openprofile-pass-'.bin2hex(random_bytes(16));
        if (!mkdir($dir, 0700)) throw new \RuntimeException('Pass temporary directory is unavailable.');
        try {
            $manifestPath = $dir.'/manifest.json';
            $signaturePath = $dir.'/signature';
            if (file_put_contents($manifestPath, $files['manifest.json']) === false
                || !@openssl_cms_sign($manifestPath, $signaturePath, $cert, $key, [], OPENSSL_CMS_DETACHED | OPENSSL_CMS_BINARY, OPENSSL_ENCODING_DER, $config['wwdr'])) {
                throw new \RuntimeException('Apple Wallet pass signing failed.');
            }
            $signature = file_get_contents($signaturePath);
            if ($signature === false || $signature === '') throw new \RuntimeException('Apple Wallet signature is missing.');
            $files['signature'] = $signature;
            $archive = $dir.'/pass.zip';
            if (class_exists(\ZipArchive::class)) {
                $zip = new \ZipArchive();
                if ($zip->open($archive, \ZipArchive::CREATE | \ZipArchive::EXCL) !== true) throw new \RuntimeException('Cannot create pass archive.');
                foreach ($files as $name => $bytes) {
                    if (!$zip->addFromString($name, $bytes)) { $zip->close(); throw new \RuntimeException('Cannot write pass archive.'); }
                }
                if (!$zip->close()) throw new \RuntimeException('Cannot finish pass archive.');
            } else {
                $zip = new \PharData($archive, 0, null, \Phar::ZIP);
                foreach ($files as $name => $bytes) $zip[$name] = $bytes;
                unset($zip);
            }
            $result = file_get_contents($archive);
            if ($result === false || $result === '') throw new \RuntimeException('Cannot read pass archive.');
            return $result;
        } finally {
            foreach (glob($dir.'/*') ?: [] as $path) @unlink($path);
            @rmdir($dir);
        }
    }
}
