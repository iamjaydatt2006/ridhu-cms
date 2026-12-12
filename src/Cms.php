<?php

declare(strict_types=1);

namespace App;

/** The CMS product itself (not the website it runs): version and file-format versions. */
final class Cms
{
    /** Semantic version of the code. Backups record it; a backup from a newer version is not restored. */
    public const VERSION = '1.10.5';

    /** Product id written into backups (independent of the white-label name, config cms.name). */
    public const PRODUCT = 'ridhu-cms';

    /**
     * Admin → Settings → Branding & Credits, used when a field is empty (credits()). Display text only: the package name
     * (PRODUCT) and the repository stay as they are.
     */
    public const CREDIT_DEFAULTS = ['credit_text' => 'Developed by', 'credit_name' => 'Jaydatt Khodave', 'credit_cms_name' => 'Ridhu CMS'];

    /**
     * Where official releases come from (Admin → Updates). Only GitHub Releases of this repository are ever downloaded;
     * the address is fixed in the code, never taken from settings or requests.
     */
    public const REPOSITORY = 'iamjaydatt2006/ridhu-cms';

    /**
     * Ed25519 public key (64 hex characters) that release packages are signed with (the .sig asset, made by the release
     * workflow from the RELEASE_SIGNING_KEY secret). '' = releases are not signed yet: the SHA-256 checksum from the
     * release is still required. Once a key is set here, every update package must carry a valid signature.
     */
    public const RELEASE_PUBLIC_KEY = '043e8d78de5173d84d6873ddecc3a1f4b0896780a94c4dcfa6580ef199c9e118';
}
