import { readdirSync, readFileSync } from 'node:fs';
import { join, relative } from 'node:path';
import ts from 'typescript';
import { describe, expect, it } from 'vitest';

/**
 * No box in Banij is left blank (owner, 2026-12-31): each says what goes in it
 * while it is empty, from `lang/{en,bn}/placeholder.php`. A box written without
 * a `placeholder` is refused here.
 */
const ROOT = join(process.cwd(), 'resources/js');

const BOXES = new Set([
    'Input',
    'input',
    'Textarea',
    'TextArea',
    'textarea',
    'PasswordInput',
    'DescriptionEditor',
    'RichTextEditor',
]);

/** Kinds of `<input>` nobody types in. */
const NOT_TYPED_IN =
    /^["'](hidden|checkbox|radio|file|range|color|submit|button)["']$/;

/** Boxes that are never empty, or are given theirs by the screen that uses them. */
const ALLOWED: Record<string, string> = {
    'components/coupons/coupon-form-sidebar.tsx':
        'passed on, and its type asks for it',
    'components/courier/callback-setup.tsx': 'read only, always filled',
    'components/forms/date-field.tsx':
        'carries the date to the form, never seen',
    'components/forms/text-area.tsx': 'the shared box itself',
    'components/forms/textarea.tsx': 'the shared box itself',
    'components/kyc/choice-list.tsx': 'a tick or a round choice',
    'components/password-input.tsx': 'the shared box itself',
    'components/payment-method-option.tsx': 'a tick or a round choice',
    'components/store-order-form/new-order-form.tsx':
        'passed on, and its type asks for it',
    'components/store-order-form/order-payment-card.tsx':
        'read only, always filled',
    'components/two-factor-setup-modal.tsx': 'read only, always filled',
    'pages/admin/suppliers/vendor-edit-dialog.tsx': 'read only, always filled',
    'pages/auth/reset-password.tsx': 'read only, always filled',
};

function screens(folder: string): string[] {
    return readdirSync(folder, { withFileTypes: true }).flatMap((entry) => {
        const path = join(folder, entry.name);

        if (entry.isDirectory()) {
            return ['ui', 'actions', 'routes', 'wayfinder'].includes(entry.name)
                ? []
                : screens(path);
        }

        return path.endsWith('.tsx') && !path.endsWith('.test.tsx')
            ? [path]
            : [];
    });
}

/** The lines of the boxes with no `placeholder` in one file. */
function bareBoxes(source: string): number[] {
    const file = ts.createSourceFile(
        'screen.tsx',
        source,
        ts.ScriptTarget.Latest,
        true,
        ts.ScriptKind.TSX,
    );
    const lines: number[] = [];

    const visit = (node: ts.Node) => {
        if (
            (ts.isJsxSelfClosingElement(node) ||
                ts.isJsxOpeningElement(node)) &&
            BOXES.has(node.tagName.getText(file))
        ) {
            const given = new Map(
                node.attributes.properties
                    .filter(ts.isJsxAttribute)
                    .map((attribute) => [
                        attribute.name.getText(file),
                        attribute.initializer?.getText(file) ?? '',
                    ]),
            );

            if (
                !given.has('placeholder') &&
                !NOT_TYPED_IN.test(given.get('type') ?? '')
            ) {
                lines.push(
                    file.getLineAndCharacterOfPosition(node.getStart(file))
                        .line + 1,
                );
            }
        }

        ts.forEachChild(node, visit);
    };

    visit(file);

    return lines;
}

describe('the hint in an empty box', () => {
    const sources = screens(ROOT).map(
        (path) => [relative(ROOT, path), readFileSync(path, 'utf8')] as const,
    );

    it('is in every box somebody types in', () => {
        const bare = sources
            .filter(([name]) => !(name in ALLOWED))
            .flatMap(([name, source]) =>
                /<(Input|input|Text[aA]rea|textarea|PasswordInput|DescriptionEditor|RichTextEditor)\b/.test(
                    source,
                )
                    ? bareBoxes(source).map((line) => `${name}:${line}`)
                    : [],
            );

        expect(sources.length).toBeGreaterThan(400);
        expect(bare).toEqual([]);
    });

    it('is a word in every dropdown, never a dash', () => {
        const dashes = sources
            .filter(([, source]) =>
                /<option\s+value=""(\s+disabled)?\s*>\s*[—–-]\s*<\/option>/.test(
                    source,
                ),
            )
            .map(([name]) => name);

        expect(dashes).toEqual([]);
    });

    it('is found missing where it is missing', () => {
        expect(bareBoxes('<Input name="a" />')).toEqual([1]);
        expect(bareBoxes('<Input name="a" placeholder="0" />')).toEqual([]);
        expect(bareBoxes('<input type="hidden" name="a" />')).toEqual([]);
    });
});
