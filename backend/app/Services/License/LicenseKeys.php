<?php

namespace App\Services\License;

/**
 * Hard-coded trust anchor of the license system.
 *
 * The build script (scripts/build-encrypted.sh) replaces PUBLIC_KEY with the
 * license-server Ed25519 public key and flips ENCODED_BUILD to true BEFORE the
 * file is encoded with ionCube, so a customer cannot swap the key, point the
 * system at a fake license server, or disable enforcement through .env.
 */
final class LicenseKeys
{
    /** base64 Ed25519 public key of the central license server */
    public const PUBLIC_KEY = '__XPOS_LICENSE_PUBLIC_KEY__';

    /** true in customer builds: enforcement cannot be turned off */
    public const ENCODED_BUILD = false;

    /** Central server URL baked into customer builds ('' = use config) */
    public const SERVER_URL = '';

    /** Random per-build secret for request-context HMAC (replaced by the build script) */
    public const BUILD_SECRET = '__XPOS_BUILD_SECRET__';
}
