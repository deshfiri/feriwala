---
paths:
    - '**/*.md'
---

# General

## vp check covers Markdown too, and CI fails on it

`vp` owns Markdown as well as TypeScript and CSS, so a badly formatted `.md` file (`requirements/*.md` included) turns the `tests` workflow red before any test runs. Format the files you changed by name: `npx vp check --fix <path>`.

Files written by a tool are left out through `fmt.ignorePatterns` in `vite.config.ts`: `.ai/**`, any `.claude/**`, `resources/data/phone-rules.json`, and the storefront's built `tailwind.css`. Add a new generated file there rather than formatting it, because the next rebuild would undo the formatting.

It can reindent a `.md` code block so it reads worse than the original, so look at the diff before committing.
