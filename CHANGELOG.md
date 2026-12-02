# Changelog

## 1.0.13 - 2026-12-02

- Coding standards fixes in the 1.0.12 changes (no behavior change); 1.0.12 was tagged but not released.

## 1.0.12 - 2026-12-02

- Preserve inherited Content-Security-Policy sources when adding widget directives.
- Track Commerce product variation change markers separately for each language.

## 1.0.11 - 2026-12-01

- Inject the hook implementation dependencies through the service container instead of calling \Drupal in the hook class.
- Use American English spelling in the README and add intentional test words to the project spell-check dictionary.

## 1.0.10 - 2026-11-30

- Save and normalize the configured site URL through Drupal's ConfigTarget API.
- Remove the unverified Drupal 13 core requirement from module metadata and installation requirements.

## 1.0.9 - 2026-11-26

- Add Drupal 13 attributed hook discovery while retaining legacy procedural hooks for Drupal 10.3 through 12.

## 1.0.8 - 2026-11-23

- Export each eligible Drupal Commerce product translation with a unique language-aware ID, while keeping existing default-language product IDs stable.
- Keep translated products in the catalog index and load product and variation entities in bounded batches.
- Expand the project description to explain the module's purpose, common uses, setup, service data, and free start.
