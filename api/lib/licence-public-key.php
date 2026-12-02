<?php
/**
 * The licence panel's PUBLIC key (PEM, ECDSA P-256). A code constant on purpose: never a setting, never the DB.
 * Empty = licensing is off and bn_licence_status() answers 'unconfigured' (LAUNCH_PLAN P4-2).
 * The owner pastes the panel's public key here at launch. A public key is not a secret.
 */

const BN_LICENCE_PUBLIC_KEY = '';
