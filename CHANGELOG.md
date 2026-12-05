# Changelog

Breaking and notable changes per release, following [Keep a Changelog](https://keepachangelog.com/en/1.1.0/). While the version is `0.x`, a minor release may break.

## [Unreleased]

## [0.1.0]

First release: headless authentication, roles, and profiles for Laravel built on Fortify and Passkeys. Includes sign-in, registration, password recovery, email verification, two-factor authentication, passkeys, tiered role hierarchy (`Owner`, `Global Admin`, `Domain Admin`, `ordinary`) with ability mapping and owner handover, profiles and usernames, avatar uploads via `studeo/images`, invitations, confirmed pending email changes, active database session management, account restriction, suspension, deletion, bounded administrator user listing, `php artisan identity:install` with optional frontend scaffolding, JSON/redirect HTTP routes, and standalone Actions. Tested on PostgreSQL and MySQL.
