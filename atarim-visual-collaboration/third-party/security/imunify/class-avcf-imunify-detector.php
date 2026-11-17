<?php
/**
 * Detects Imunify Security.
 *
 * @package atarim-visual-collaboration
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

class AVCF_Imunify_Detector {

    public function __construct() {}

    public function avcf_imunify_is_available() {
        return defined( 'IMUNIFY_SECURITY_PATH' ) && class_exists( 'CloudLinux\\Imunify\\App\\Plugin' );
    }

    public function avcf_imunify_version() {
        return defined( 'IMUNIFY_SECURITY_VERSION' ) ? IMUNIFY_SECURITY_VERSION : '';
    }
}
