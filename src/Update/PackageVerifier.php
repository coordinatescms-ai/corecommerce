<?php

namespace App\Update;

/**
 * Decides whether an update package (a zip) may be trusted. Nothing is unpacked here: the zip is read as a stream.
 *
 * A package holds manifest.json (version, requirements, the sha256 and size of EVERY file, files to remove) and manifest.sig
 * (an Ed25519 signature of the exact bytes of manifest.json). The signature authenticates the manifest, the manifest
 * authenticates every file, so one signature covers the whole package. Checked, in this order:
 *  - the zip itself: size, number of entries, safe names (no "..", absolute paths, backslashes, symlinks, duplicates that
 *    differ only in letter case), zip-bomb limits (declared and really read);
 *  - the signature, against the trusted keys; only then is the manifest read at all;
 *  - the manifest: product, a newer version (no downgrade), PHP requirement, every path inside the zones the core owns;
 *  - the files: the zip contains exactly the files of the manifest, each with the declared size and sha256.
 *
 * @phpstan-type Verified array{manifest:array<string,mixed>,key_id:string,signature:string,files:int,bytes:int}
 */
final class PackageVerifier
{
    public const MAX_ENTRIES = 20000;
    public const MAX_TOTAL_BYTES = 524288000; // 500 MB unpacked
    public const MAX_ENTRY_BYTES = 52428800;  // 50 MB per file
    public const MAX_MANIFEST_BYTES = 8388608;
    public const MAX_RATIO = 200;
    public const MANIFEST = 'manifest.json';
    public const SIGNATURE = 'manifest.sig';

    /** @param list<string> $trustedKeys raw 32-byte public keys */
    public function __construct(private array $trustedKeys)
    {
    }

    /**
     * @param array<string,mixed>|null $expected the release the server announced (version, package.signature); null for a local package
     * @return array{manifest:array<string,mixed>,key_id:string,signature:string,files:int,bytes:int}
     * @throws \RuntimeException message = translation key
     */
    public function verify(string $zipPath, string $currentVersion, string $phpVersion = PHP_VERSION, ?array $expected = null): array
    {
        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            throw new \RuntimeException('updates_error_sodium_missing');
        }

        if ($this->trustedKeys === []) {
            throw new \RuntimeException('updates_error_no_trusted_key');
        }

        if (!class_exists(\ZipArchive::class)) {
            throw new \RuntimeException('updates_error_zip_missing');
        }

        if (!is_file($zipPath) || is_link($zipPath) || filesize($zipPath) > UpdateFeed::MAX_PACKAGE_BYTES) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        $zip = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::RDONLY) !== true) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        try {
            return $this->check($zip, $currentVersion, $phpVersion, $expected);
        } finally {
            $zip->close();
        }
    }

    /** @return array{manifest:array<string,mixed>,key_id:string,signature:string,files:int,bytes:int} */
    private function check(\ZipArchive $zip, string $currentVersion, string $phpVersion, ?array $expected): array
    {
        $entries = $this->entries($zip);

        foreach ([self::MANIFEST, self::SIGNATURE] as $required) {
            if (!isset($entries[$required])) {
                throw new \RuntimeException('updates_error_manifest');
            }
        }

        $manifestJson = $zip->getFromName(self::MANIFEST, self::MAX_MANIFEST_BYTES + 1);
        $signatureText = $zip->getFromName(self::SIGNATURE, 256);

        if (!is_string($manifestJson) || strlen($manifestJson) > self::MAX_MANIFEST_BYTES || !is_string($signatureText)) {
            throw new \RuntimeException('updates_error_manifest');
        }

        $signature = base64_decode(trim($signatureText), true);

        if ($signature === false || strlen($signature) !== SODIUM_CRYPTO_SIGN_BYTES) {
            throw new \RuntimeException('updates_error_signature');
        }

        $keyId = null;

        foreach ($this->trustedKeys as $key) {
            if (strlen($key) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES && sodium_crypto_sign_verify_detached($signature, $manifestJson, $key)) {
                $keyId = TrustedKeys::id($key);
                break;
            }
        }

        if ($keyId === null) {
            throw new \RuntimeException('updates_error_signature');
        }

        // from here the manifest is authentic: it was signed by a trusted key
        $manifest = $this->manifest($manifestJson);

        if (version_compare($manifest['version'], $currentVersion, '<=')) {
            throw new \RuntimeException('updates_error_not_newer');
        }

        if (version_compare($phpVersion, $manifest['min_php'], '<')) {
            throw new \RuntimeException('updates_error_php_old');
        }

        if ($expected !== null) {
            $announced = $expected['package']['signature'] ?? null;

            if (($expected['version'] ?? null) !== $manifest['version'] || ($announced !== null && $announced !== base64_encode($signature))) {
                throw new \RuntimeException('updates_error_feed_mismatch');
            }
        }

        $listed = array_keys($manifest['files']);
        $inZip = array_diff(array_keys($entries), [self::MANIFEST, self::SIGNATURE]);

        if (array_diff($listed, $inZip) !== [] || array_diff($inZip, $listed) !== []) {
            throw new \RuntimeException('updates_error_files_mismatch');
        }

        $bytes = 0;

        foreach ($manifest['files'] as $path => $info) {
            $this->hashEntry($zip, $path, $info['sha256'], $info['size']);
            $bytes += $info['size'];
        }

        return ['manifest' => $manifest, 'key_id' => $keyId, 'signature' => base64_encode($signature), 'files' => count($listed), 'bytes' => $bytes];
    }

    /**
     * Names and limits of all entries. @return array<string,int> name => index
     * @throws \RuntimeException
     */
    private function entries(\ZipArchive $zip): array
    {
        if ($zip->numFiles < 2 || $zip->numFiles > self::MAX_ENTRIES + 2) {
            throw new \RuntimeException('updates_error_zip_bomb');
        }

        $entries = [];
        $lower = [];
        $total = 0;

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);

            if ($stat === false) {
                throw new \RuntimeException('updates_error_zip_invalid');
            }

            $name = (string) $stat['name'];

            if ($name !== self::MANIFEST && $name !== self::SIGNATURE && !UpdatePaths::isSafe($name)) {
                throw new \RuntimeException('updates_error_zip_unsafe');
            }

            $opsys = 0;
            $attributes = 0;

            if ($zip->getExternalAttributesIndex($i, $opsys, $attributes) && $opsys === \ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) !== 0100000 && (($attributes >> 16) & 0170000) !== 0) {
                throw new \RuntimeException('updates_error_zip_unsafe'); // a symlink, device, directory...
            }

            $key = strtolower($name);

            if (isset($entries[$name]) || isset($lower[$key])) {
                throw new \RuntimeException('updates_error_zip_unsafe');
            }

            $size = (int) $stat['size'];
            $compressed = (int) $stat['comp_size'];

            if ($size > self::MAX_ENTRY_BYTES || ($size > 1048576 && ($compressed < 1 || intdiv($size, $compressed) > self::MAX_RATIO))) {
                throw new \RuntimeException('updates_error_zip_bomb');
            }

            $total += $size;

            if ($total > self::MAX_TOTAL_BYTES) {
                throw new \RuntimeException('updates_error_zip_bomb');
            }

            $entries[$name] = $i;
            $lower[$key] = true;
        }

        return $entries;
    }

    /**
     * @return array{product:string,version:string,released_at:?string,min_php:string,security:bool,changelog:array<string,list<string>>,files:array<string,array{sha256:string,size:int}>,removed:list<string>,plugins_min:array<string,string>}
     * @throws \RuntimeException
     */
    private function manifest(string $json): array
    {
        $release = UpdateFeed::parseManifest($json);
        $data = json_decode($json, true, 8);

        if ($release === null || !is_array($data) || !is_array($data['files'] ?? null) || $data['files'] === [] || count($data['files']) > self::MAX_ENTRIES) {
            throw new \RuntimeException('updates_error_manifest');
        }

        $files = [];

        foreach ($data['files'] as $path => $info) {
            $path = (string) $path;

            if (!is_array($info) || !is_string($info['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $info['sha256']) || !is_int($info['size'] ?? null) || $info['size'] < 0 || $info['size'] > self::MAX_ENTRY_BYTES) {
                throw new \RuntimeException('updates_error_manifest');
            }

            if (!UpdatePaths::isManaged($path)) {
                throw new \RuntimeException('updates_error_path_not_allowed');
            }

            $files[$path] = ['sha256' => $info['sha256'], 'size' => $info['size']];
        }

        $removed = $data['removed'] ?? [];

        if (!is_array($removed) || !array_is_list($removed) || count($removed) > self::MAX_ENTRIES) {
            throw new \RuntimeException('updates_error_manifest');
        }

        foreach ($removed as $path) {
            if (!is_string($path)) {
                throw new \RuntimeException('updates_error_manifest');
            }

            if (!UpdatePaths::isManaged($path)) {
                throw new \RuntimeException('updates_error_path_not_allowed');
            }

            if (isset($files[$path])) {
                throw new \RuntimeException('updates_error_manifest');
            }
        }

        // plugins_min: the lowest version of a plugin that works with this core ({"stripe": "1.2.0"}); older installed ones are only warned about
        $pluginsMin = $data['plugins_min'] ?? [];

        if (!is_array($pluginsMin) || count($pluginsMin) > 200) {
            throw new \RuntimeException('updates_error_manifest');
        }

        foreach ($pluginsMin as $slug => $min) {
            if (!is_string($slug) || !preg_match('/^[a-z0-9][a-z0-9-]{1,48}$/', $slug) || !is_string($min) || !preg_match('/^\d{1,4}\.\d{1,4}\.\d{1,4}$/', $min)) {
                throw new \RuntimeException('updates_error_manifest');
            }
        }

        return ['product' => UpdateFeed::PRODUCT, 'version' => $release['version'], 'released_at' => $release['released_at'], 'min_php' => $release['min_php'],
            'security' => $release['security'], 'changelog' => $release['changelog'], 'files' => $files, 'removed' => array_values($removed), 'plugins_min' => $pluginsMin];
    }

    /** Reads one entry as a stream and compares its sha256 and size; reads no more than declared (a lying header cannot unpack a bomb). */
    private function hashEntry(\ZipArchive $zip, string $path, string $sha256, int $size): void
    {
        $stream = $zip->getStream($path);

        if (!is_resource($stream)) {
            throw new \RuntimeException('updates_error_zip_invalid');
        }

        $hash = hash_init('sha256');
        $read = 0;

        while (!feof($stream)) {
            $chunk = fread($stream, 65536);

            if ($chunk === false) {
                fclose($stream);
                throw new \RuntimeException('updates_error_zip_invalid');
            }

            $read += strlen($chunk);

            if ($read > $size) {
                fclose($stream);
                throw new \RuntimeException('updates_error_hash');
            }

            hash_update($hash, $chunk);
        }

        fclose($stream);

        if ($read !== $size || !hash_equals($sha256, hash_final($hash))) {
            throw new \RuntimeException('updates_error_hash');
        }
    }
}
