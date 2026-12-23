<?php

declare(strict_types=1);

namespace SendOink\Tests\Support;

/**
 * A certificate that signs itself, made for one run of the tests: no key is kept in the repository.
 */
final class Certificate
{
    /**
     * Makes one for a name, with its key, and gives the path of the file with both.
     */
    public static function make(string $folder, string $name): string
    {
        // PHP for Windows looks for OpenSSL's settings where nobody put them.
        $settings = "{$folder}/openssl.cnf";
        file_put_contents($settings, "[req]\ndistinguished_name=dn\nx509_extensions=ext\n[dn]\n[ext]\nsubjectAltName=DNS:{$name}\nbasicConstraints=critical,CA:TRUE\n");
        $options = ['config' => $settings, 'private_key_bits' => 2048, 'digest_alg' => 'sha256', 'x509_extensions' => 'ext'];

        $key = openssl_pkey_new($options);
        $request = $key === false ? false : openssl_csr_new(['commonName' => $name], $key, $options);
        $certificate = $request === false ? false : openssl_csr_sign($request, null, $key, 1, $options);

        if ($certificate === false || ! openssl_x509_export($certificate, $public) || ! openssl_pkey_export($key, $private, null, $options)) {
            throw new \RuntimeException('No certificate: '.openssl_error_string());
        }

        file_put_contents("{$folder}/{$name}.pem", $public.$private);

        return "{$folder}/{$name}.pem";
    }
}
