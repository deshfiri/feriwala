<?php

/*
 * Account lifecycle rules (2026-12-06).
 *
 * Banij never deletes or erases an account. Admin and Super Admin accounts are
 * never removed, partners and suppliers cannot remove their own, and an account
 * that should stop is suspended, or closed until it is reopened (D148), by
 * someone authorised, keeping every record. Erasure stays in the code only so its safeguards keep being
 * tested; it is off, and nothing on any screen or in the environment turns it
 * on. Turning it back on is a decision for the owner, made in code.
 */
return [
    'erasure_enabled' => false,
];
