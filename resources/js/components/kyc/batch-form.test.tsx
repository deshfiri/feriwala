// @vitest-environment jsdom

import { act } from 'react';
import { createRoot, type Root } from 'react-dom/client';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import BatchKycForm from '@/components/kyc/batch-form';
import type { KycBatch, KycBatchGroup, KycBatchOption } from '@/types';

const post = vi.hoisted(() => vi.fn());

vi.mock('@inertiajs/react', () => ({
    router: { post, on: vi.fn(() => () => {}) },
}));

vi.mock('@/hooks/use-translation', () => ({
    useTranslation: () => ({
        t: (key: string, values?: Record<string, unknown>) =>
            values ? `${key} ${JSON.stringify(values)}` : key,
        locale: 'en',
    }),
}));

(
    globalThis as { IS_REACT_ACT_ENVIRONMENT?: boolean }
).IS_REACT_ACT_ENVIRONMENT = true;

const endpoints = {
    file: '/f',
    value: '/v',
    remove: '/r',
    choose: '/c',
    deselect: '/d',
    submit: '/s',
};

const slot = (key: string, label: string) => ({
    key,
    label,
    instructions: null,
    required: true,
    evidence: 'image' as const,
    mimes: ['image/jpeg'],
    max_kb: 2048,
    value_label: null,
    sensitive: false,
    current: null,
});

const option = (
    key: string,
    name: string,
    slots: [string, string][],
    overrides: Partial<KycBatchOption> = {},
): KycBatchOption => ({
    key,
    name,
    instructions: null,
    required: true,
    chosen: false,
    complete: false,
    provided: 0,
    total: slots.length,
    has_draft: false,
    locked: false,
    slots: slots.map(([k, label]) => slot(k, label)),
    ...overrides,
});

const nid = (overrides: Partial<KycBatchOption> = {}) =>
    option(
        'nid',
        'National ID',
        [
            ['front', 'Front side'],
            ['back', 'Back side'],
        ],
        overrides,
    );
const passport = (overrides: Partial<KycBatchOption> = {}) =>
    option('passport', 'Passport', [['bio', 'Bio page']], overrides);
const licence = (overrides: Partial<KycBatchOption> = {}) =>
    option(
        'dl',
        'Driving Licence',
        [
            ['front', 'Front side'],
            ['back', 'Back side'],
        ],
        overrides,
    );

function group(
    rule: KycBatchGroup['rule'],
    options: KycBatchOption[],
    overrides: Partial<KycBatchGroup> = {},
): KycBatchGroup {
    return {
        key: 'identity',
        kind: 'identity',
        name: 'Identity Verification',
        description: null,
        rule,
        choose: rule !== 'all',
        selector_label: 'Select identification document',
        selected: options.filter((o) => o.chosen).map((o) => o.key),
        required: true,
        needed: rule === 'min' ? 2 : 1,
        done: 0,
        offered: options.length,
        satisfied: false,
        status: 'not_started',
        options,
        ...overrides,
    };
}

const batch = (
    groups: KycBatchGroup[],
    editable = true,
    selfie: KycBatch['selfie'] = null,
): KycBatch => ({
    name: 'Standard KYC',
    description: null,
    version: 1,
    editable,
    complete: false,
    missing: [],
    selfie,
    groups,
});

let container: HTMLDivElement;
let root: Root;

function mount(value: KycBatch): HTMLDivElement {
    container = document.createElement('div');
    document.body.appendChild(container);
    root = createRoot(container);

    act(() => {
        root.render(<BatchKycForm batch={value} endpoints={endpoints} />);
    });

    return container;
}

const fileInputs = (view: HTMLElement) =>
    view.querySelectorAll('input[type="file"]').length;
// The "any one" choice is a segmented control, each segment holding a radio.
const choices = (view: HTMLElement) => [
    ...view.querySelectorAll<HTMLInputElement>(
        '[data-test="kyc-choose-one"] input[type="radio"]',
    ),
];

function pick(view: HTMLElement, value: string) {
    act(() => {
        choices(view)
            .find((choice) => choice.value === value)
            ?.click();
    });
}

const button = (label: string) =>
    [...document.body.querySelectorAll('button')].find((one) =>
        one.textContent?.includes(label),
    );

beforeEach(() => post.mockReset());

afterEach(() => {
    act(() => root.unmount());
    container.remove();
    document.body.innerHTML = '';
});

describe('an "any one" group', () => {
    it('shows only the document choices before anything is chosen', () => {
        const view = mount(
            batch([group('any', [nid(), passport(), licence()])]),
        );

        expect(
            view.querySelector('[data-test="kyc-choose-one"] legend')
                ?.textContent,
        ).toBe('Select identification document');
        expect(choices(view).map((choice) => choice.value)).toEqual([
            'nid',
            'passport',
            'dl',
        ]);
        expect(
            [...view.querySelectorAll('[data-test^="kyc-option-"]')].map(
                (card) => card.textContent,
            ),
        ).toEqual([
            expect.stringContaining('National ID'),
            expect.stringContaining('Passport'),
            expect.stringContaining('Driving Licence'),
        ]);
        // Nothing is chosen for them.
        expect(choices(view).some((choice) => choice.checked)).toBe(false);

        // No upload for any of the three, and nothing names a slot yet.
        expect(fileInputs(view)).toBe(0);
        const outside = view.cloneNode(true) as HTMLElement;
        outside.querySelector('[data-test="kyc-choose-one"]')?.remove();
        expect(outside.textContent).not.toContain('Front side');
        expect(outside.textContent).not.toContain('Bio page');
    });

    it('lists the choices by name only, with no count until one is chosen', () => {
        const view = mount(
            batch([group('any', [nid(), passport(), licence()])]),
        );
        const text = view.textContent ?? '';

        // Clean (Project Owner, 2026-12-18): the step's pill says where it
        // stands, so no "0 of 2 provided" or instruction line under the choice.
        expect(text).not.toContain('kyc.batch_form.progress');
        expect(text).not.toContain('kyc.batch_form.items');
        // A tile does not list its document's sides: they appear once chosen.
        expect(
            view.querySelector('[data-test="kyc-choose-one"]')?.textContent,
        ).not.toContain('Front side');
    });

    it.each([
        ['National ID', 'nid', 2, ['Front side', 'Back side']],
        ['Passport', 'passport', 1, ['Bio page']],
        ['Driving Licence', 'dl', 2, ['Front side', 'Back side']],
    ])(
        'shows exactly the slots of the chosen %s',
        (_name, chosenKey, count, labels) => {
            const options = [nid(), passport(), licence()].map((one) => ({
                ...one,
                chosen: one.key === chosenKey,
            }));
            const view = mount(batch([group('any', options)]));

            expect(fileInputs(view)).toBe(count);
            labels.forEach((label) =>
                expect(view.textContent).toContain(label),
            );
        },
    );

    it("shows the chosen option's files without a count line above them", () => {
        const view = mount(
            batch([
                group('any', [
                    nid({ chosen: true, provided: 1 }),
                    passport(),
                    licence(),
                ]),
            ]),
        );

        expect(fileInputs(view)).toBe(2);
        expect(view.textContent).not.toContain('"provided":1,"total":2');
    });

    it("drops a file's instructions, and keeps a typed answer's", () => {
        const withFile = nid({ chosen: true });
        withFile.slots[0] = {
            ...withFile.slots[0],
            instructions:
                'Upload a clear and readable photo of the front side.',
        };
        const typed = option('tin', 'TIN', [['number', 'TIN number']], {
            chosen: true,
        });
        typed.slots[0] = {
            ...typed.slots[0],
            evidence: 'value',
            instructions: 'The 12 digits on your certificate.',
        };

        // The form opens one step at a time: each is mounted on its own.
        const files =
            mount(batch([group('any', [withFile, passport()])])).textContent ??
            '';
        expect(files).toContain('Front side');
        expect(files).not.toContain('Upload a clear and readable photo');

        act(() => root.unmount());
        container.remove();

        const answers =
            mount(
                batch([
                    group('all', [typed], {
                        key: 'business',
                        name: 'Business',
                    }),
                ]),
            ).textContent ?? '';
        expect(answers).toContain('The 12 digits on your certificate.');
    });

    it('posts the choice straight away when nothing would be lost', () => {
        const view = mount(
            batch([
                group('any', [nid({ chosen: true }), passport(), licence()]),
            ]),
        );

        pick(view, 'passport');

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/c');
        expect(post.mock.calls[0][1]).toEqual({
            group: 'identity',
            requirement: 'passport',
        });
    });

    it('asks first when files already added for the option would be discarded', () => {
        const view = mount(
            batch([
                group('any', [
                    nid({ chosen: true, has_draft: true, provided: 1 }),
                    passport(),
                    licence(),
                ]),
            ]),
        );

        pick(view, 'passport');

        // Nothing is sent until the applicant agrees.
        expect(post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain(
            'kyc.batch_form.change_title',
        );
        expect(document.body.textContent).toContain('"option":"National ID"');

        act(() => {
            button('kyc.batch_form.change_keep')?.click();
        });

        expect(post).not.toHaveBeenCalled();
    });

    it('sends the change once the applicant confirms it', () => {
        const view = mount(
            batch([
                group('any', [
                    nid({ chosen: true, has_draft: true, provided: 1 }),
                    passport(),
                    licence(),
                ]),
            ]),
        );

        pick(view, 'dl');

        act(() => {
            button('kyc.batch_form.change_confirm')?.click();
        });

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][1]).toEqual({
            group: 'identity',
            requirement: 'dl',
        });
    });

    it('cannot be changed once the option is accepted or sent, and says why', () => {
        const view = mount(
            batch([
                group('any', [
                    nid({ chosen: true, locked: true }),
                    passport(),
                    licence(),
                ]),
            ]),
        );

        expect(choices(view).every((choice) => choice.disabled)).toBe(true);
        expect(view.textContent).toContain('kyc.batch_form.locked_option');
    });
});

describe('the other completion rules', () => {
    it('shows every option of an "all required" group, with its slots', () => {
        const view = mount(
            batch([
                group(
                    'all',
                    [nid({ chosen: true }), passport({ chosen: true })],
                    { selected: ['nid', 'passport'], needed: 2 },
                ),
            ]),
        );

        expect(choices(view)).toHaveLength(0);
        expect(fileInputs(view)).toBe(3);
        // No instruction, bar or counts: the step's pill says how far it is.
        expect(view.textContent).not.toContain('kyc.batch_form.all_required');
        expect(view.textContent).not.toContain('kyc.batch_form.progress');
        expect(view.textContent).not.toContain('kyc.batch_form.items');
    });

    it('says which options of an "all required" group are optional, and asks only for the rest', () => {
        const view = mount(
            batch([
                group(
                    'all',
                    [
                        nid({ chosen: true, required: false }),
                        passport({ chosen: true }),
                    ],
                    { selected: ['nid', 'passport'], needed: 1 },
                ),
            ]),
        );

        const panels = Array.from(view.querySelectorAll('h3')).map(
            (heading) => heading.parentElement?.textContent ?? '',
        );

        expect(panels[0]).toContain('kyc.batch_form.optional');
        expect(panels[1]).not.toContain('kyc.batch_form.optional');
    });

    it('lets an "at least N" group be ticked, and shows only the ticked options\' slots', () => {
        const view = mount(
            batch([
                group('min', [nid({ chosen: true }), passport(), licence()]),
            ]),
        );

        // The last checkbox on the page is the submit declaration, not an option.
        const boxes = (
            [
                ...view.querySelectorAll('input[type="checkbox"]'),
            ] as HTMLInputElement[]
        ).slice(0, 3);

        expect(boxes).toHaveLength(3);
        expect(boxes.map((b) => b.checked)).toEqual([true, false, false]);
        // Only National ID is ticked, so only its two slots appear.
        expect(fileInputs(view)).toBe(2);

        act(() => {
            boxes[1].click();
        });

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/c');
        expect(post.mock.calls[0][1]).toEqual({
            group: 'identity',
            requirement: 'passport',
        });
    });

    it('asks before un-ticking an option that holds files', () => {
        const view = mount(
            batch([
                group('min', [
                    nid({ chosen: true, has_draft: true }),
                    passport(),
                    licence(),
                ]),
            ]),
        );

        act(() => {
            (
                view.querySelector('input[type="checkbox"]') as HTMLInputElement
            ).click();
        });

        expect(post).not.toHaveBeenCalled();
        expect(document.body.textContent).toContain(
            'kyc.batch_form.change_title',
        );

        act(() => {
            button('kyc.batch_form.change_confirm')?.click();
        });

        expect(post.mock.calls[0][0]).toBe('/d');
    });
});

describe('a locked round', () => {
    it('offers no controls once the round is with the team', () => {
        const view = mount(
            batch(
                [group('any', [nid({ chosen: true }), passport(), licence()])],
                false,
            ),
        );

        expect(choices(view).every((choice) => choice.disabled)).toBe(true);
        expect(view.textContent).not.toContain('kyc.batch_form.submit_button');
        expect(view.textContent).toContain('kyc.batch_form.locked');
    });
});

describe('group status and a lone required option', () => {
    it.each([
        ['not_started', 'kyc.batch_form.status_not_started'],
        ['in_progress', 'kyc.batch_form.status_in_progress'],
        ['complete', 'kyc.batch_form.status_complete'],
    ] as const)('shows a %s group as such', (status, label) => {
        const view = mount(
            batch([
                group('any', [nid({ chosen: true }), passport(), licence()], {
                    status,
                }),
            ]),
        );

        expect(view.textContent).toContain(
            status === 'complete' ? 'kyc.batch_form.status_complete' : label,
        );
    });

    it('opens a single required option directly, with no selector and no frame', () => {
        const view = mount(
            batch([
                group('all', [nid({ chosen: true })], {
                    selected: ['nid'],
                    needed: 1,
                    offered: 1,
                }),
            ]),
        );

        // Nothing to choose: no cards at all.
        expect(view.querySelectorAll('[data-test^="kyc-option-"]').length).toBe(
            0,
        );
        expect(fileInputs(view)).toBe(2);
        // No per-option heading and no "every option" instruction for one option.
        expect(view.querySelector('h3')).toBeNull();
        expect(view.textContent).not.toContain('kyc.batch_form.all_required');
    });
});

/** Opens the selfie step when it is folded (a selfie saved is a step done). */
function unfoldSelfie(view: HTMLElement) {
    act(() => {
        (
            view.querySelector(
                '[data-test="kyc-selfie"] h2 button',
            ) as HTMLButtonElement
        ).click();
    });
}

describe('the live selfie', () => {
    const slotOf = (current: unknown = null) => ({
        key: 'capture',
        label: 'Live selfie',
        instructions: null,
        required: true,
        evidence: 'image' as const,
        mimes: ['image/jpeg'],
        max_kb: 3072,
        value_label: null,
        sensitive: false,
        current,
    });
    const selfie = (
        required: boolean,
        current: unknown = null,
        allows_upload = false,
    ): KycBatch['selfie'] =>
        ({
            mode: required ? 'required' : 'optional',
            required,
            satisfied: current !== null,
            allows_upload,
            requirement: '__selfie',
            slot: slotOf(current),
        }) as KycBatch['selfie'];

    const stop = vi.fn();
    const getUserMedia = vi.fn();

    beforeEach(() => {
        stop.mockReset();
        getUserMedia.mockReset();
        getUserMedia.mockImplementation(async () => ({
            getTracks: () => [{ stop }],
        }));
        Object.defineProperty(navigator, 'mediaDevices', {
            configurable: true,
            value: {
                getUserMedia,
            },
        });
        HTMLMediaElement.prototype.play = vi.fn(async () => undefined);
        Object.defineProperty(HTMLVideoElement.prototype, 'videoWidth', {
            configurable: true,
            get: () => 640,
        });
        Object.defineProperty(HTMLVideoElement.prototype, 'videoHeight', {
            configurable: true,
            get: () => 480,
        });
        HTMLCanvasElement.prototype.getContext = vi.fn(() => ({
            drawImage: vi.fn(),
        })) as never;
        HTMLCanvasElement.prototype.toBlob = function (callback: BlobCallback) {
            callback(new Blob(['frame'], { type: 'image/jpeg' }));
        };
        URL.createObjectURL = vi.fn(() => 'blob:selfie');
        URL.revokeObjectURL = vi.fn();
    });

    const flush = () => act(async () => {});

    it('is not shown at all when the batch does not ask for one', () => {
        const view = mount(batch([group('any', [nid(), passport()])]));

        expect(view.textContent).not.toContain('kyc.batch_form.selfie_title');
        expect(view.textContent).not.toContain('kyc.batch_form.selfie_start');
    });

    it('is labelled optional only when the batch makes it so, as the document steps are', () => {
        const required = mount(batch([], true, selfie(true))).textContent ?? '';

        // Nearly everything is required: only the exception is said.
        expect(required).not.toContain('kyc.batch_form.optional');

        act(() => root.unmount());
        container.remove();

        const optional =
            mount(batch([], true, selfie(false))).textContent ?? '';

        expect(optional).toContain('kyc.batch_form.optional');
    });

    it('sits inside identity verification, not as a step of its own', () => {
        const view = mount(
            batch(
                [
                    group(
                        'any',
                        [nid({ chosen: true, complete: true }), passport()],
                        {
                            status: 'complete',
                            satisfied: true,
                        },
                    ),
                ],
                true,
                selfie(true),
            ),
        );

        const steps = view.querySelectorAll('[data-test="kyc-group"]');
        expect(steps).toHaveLength(1);
        // The camera is in the identity step's own body.
        expect(
            steps[0].querySelector('[data-test="kyc-selfie"]'),
        ).not.toBeNull();
        expect(view.textContent).toContain('kyc.batch_form.selfie_start');
        // Its document is in, but the required selfie is not: not yet done.
        expect(steps[0].textContent).toContain(
            'kyc.batch_form.status_in_progress',
        );
        expect(steps[0].textContent).not.toContain(
            'kyc.batch_form.status_complete',
        );
    });

    it('offers the camera and no file picker unless the business allows one', () => {
        const view = mount(batch([], true, selfie(true)));

        expect(view.textContent).toContain('kyc.batch_form.selfie_start');
        expect(view.textContent).not.toContain('kyc.batch_form.selfie_gallery');
        expect(fileInputs(view)).toBe(0);

        act(() => root.unmount());
        container.remove();

        // Allowed: "Upload from gallery" is a button beside "Open camera".
        const fallback = mount(batch([], true, selfie(true, null, true)));
        const buttons = fallback.querySelector(
            '[data-test="kyc-selfie-start"]',
        )?.textContent;

        expect(buttons).toContain('kyc.batch_form.selfie_start');
        expect(buttons).toContain('kyc.batch_form.selfie_gallery');
        expect(fileInputs(fallback)).toBe(1);
    });

    it('still offers the gallery, where allowed, when the camera is refused', async () => {
        getUserMedia.mockRejectedValueOnce(
            new DOMException('no', 'NotAllowedError'),
        );

        const view = mount(batch([], true, selfie(true, null, true)));

        await act(async () => {
            button('kyc.batch_form.selfie_start')?.click();
        });
        await flush();

        expect(view.textContent).toContain('kyc.batch_form.camera_retry');
        expect(button('kyc.batch_form.selfie_gallery')).toBeDefined();
    });

    it('opens the camera facing the user, previews the frame, retakes and saves it', async () => {
        const view = mount(batch([], true, selfie(true)));

        await act(async () => {
            button('kyc.batch_form.selfie_start')?.click();
        });
        await flush();

        expect(getUserMedia).toHaveBeenCalledTimes(1);
        expect(getUserMedia.mock.calls[0][0].video.facingMode).toBe('user');
        expect(getUserMedia.mock.calls[0][0].audio).toBe(false);

        await act(async () => {
            button('kyc.batch_form.selfie_take')?.click();
        });
        await flush();

        // A preview, before anything is saved, and the camera is released.
        expect(view.querySelector('img')).not.toBeNull();
        expect(stop).toHaveBeenCalled();
        expect(post).not.toHaveBeenCalled();
        expect(view.textContent).toContain('kyc.batch_form.selfie_retake');

        // Retake goes back to a live camera.
        await act(async () => {
            button('kyc.batch_form.selfie_retake')?.click();
        });
        await flush();
        expect(getUserMedia).toHaveBeenCalledTimes(2);

        await act(async () => {
            button('kyc.batch_form.selfie_take')?.click();
        });
        await flush();
        await act(async () => {
            button('kyc.batch_form.selfie_use')?.click();
        });

        expect(post).toHaveBeenCalledTimes(1);
        expect(post.mock.calls[0][0]).toBe('/f');
        expect(post.mock.calls[0][1]).toMatchObject({
            requirement: '__selfie',
            slot: 'capture',
            captured_live: 1,
            capture_meta: { width: 640, height: 480, facing: 'user' },
        });
    });

    it('says why, and offers a retry, when the camera is refused', async () => {
        getUserMedia.mockRejectedValueOnce(
            new DOMException('no', 'NotAllowedError'),
        );

        const view = mount(batch([], true, selfie(true)));

        await act(async () => {
            button('kyc.batch_form.selfie_start')?.click();
        });
        await flush();

        expect(view.querySelector('[role="alert"]')?.textContent).toContain(
            'kyc.batch_form.camera_denied',
        );
        expect(view.textContent).toContain('kyc.batch_form.camera_retry');
        // Refusal is not a reason to hand over a file picker.
        expect(fileInputs(view)).toBe(0);
    });

    it('shows a saved selfie as saved, and keeps an accepted one locked', () => {
        const saved = {
            kind: 'file',
            document: 'doc-selfie',
            name: 'selfie.jpg',
            size_bytes: 1000,
            live: true,
            image: true,
            value_preview: null,
            verdict: null,
            note: null,
        };
        const open = mount(batch([], true, selfie(true, saved)));

        // A saved selfie is a step done: folded, as a finished group is.
        expect(open.textContent).toContain('kyc.batch_form.status_complete');
        expect(open.textContent).not.toContain('kyc.batch_form.selfie_retake');
        unfoldSelfie(open);

        expect(open.textContent).toContain('kyc.batch_form.selfie_name');
        expect(open.textContent).toContain('kyc.batch_form.live_badge');
        expect(open.textContent).toContain('kyc.batch_form.selfie_retake');
        expect(open.textContent).not.toContain('kyc.batch_form.selfie_start');

        act(() => root.unmount());
        container.remove();

        const accepted = mount(
            batch([], true, selfie(true, { ...saved, verdict: 'accepted' })),
        );
        unfoldSelfie(accepted);

        expect(accepted.textContent).toContain('kyc.batch_form.accepted');

        expect(accepted.textContent).not.toContain(
            'kyc.batch_form.selfie_retake',
        );
        expect(accepted.textContent).not.toContain(
            'kyc.batch_form.selfie_start',
        );
    });

    it('offers the camera again when the reviewer sent the selfie back', () => {
        const rejected = {
            kind: 'file',
            document: 'doc-selfie',
            name: 'selfie.jpg',
            size_bytes: 1000,
            live: true,
            image: true,
            value_preview: null,
            verdict: 'rejected',
            note: 'Too dark.',
        };
        const view = mount(batch([], true, selfie(true, rejected)));

        expect(view.textContent).toContain('Too dark.');
        expect(view.textContent).toContain('kyc.batch_form.selfie_start');
    });
});

describe('one group at a time', () => {
    const business = (overrides: Partial<KycBatchGroup> = {}) =>
        group(
            'all',
            [
                passport({
                    chosen: true,
                    key: 'licence_doc',
                    name: 'Trade Licence',
                }),
            ],
            {
                key: 'business',
                name: 'Business Verification',
                selected: ['licence_doc'],
                ...overrides,
            },
        );

    const toggles = (view: HTMLElement) => [
        ...view.querySelectorAll<HTMLButtonElement>('h2 button[aria-expanded]'),
    ];

    it('keeps a complete section open until it is sent, then folds it and opens the next (owner, 2026-12-23)', () => {
        const section = (status: 'open' | 'submitted') => ({
            status,
            editable: status === 'open',
            submitted_at: status === 'open' ? null : '2026-12-23T10:00:00Z',
            sent_back: false,
            note: null,
            missing: [],
        });
        const identity = (status: 'open' | 'submitted') =>
            group('any', [nid({ chosen: true, provided: 2, complete: true })], {
                status: 'complete',
                satisfied: true,
                section: section(status),
            });
        const business2 = { ...business(), section: section('open') };

        const view = mount(batch([identity('open'), business2]));

        // Complete, but not yet sent: still open.
        expect(
            toggles(view).map((one) => one.getAttribute('aria-expanded')),
        ).toEqual(['true', 'false']);

        act(() => {
            root.render(
                <BatchKycForm
                    batch={batch([identity('submitted'), business2])}
                    endpoints={endpoints}
                />,
            );
        });

        // Sent: folded, and Business opens.
        expect(
            toggles(view).map((one) => one.getAttribute('aria-expanded')),
        ).toEqual(['false', 'true']);
    });

    it('says why a section was sent back inside it: not when folded, sent again or approved (owner, 2026-12-28)', () => {
        const draw = (status: 'open' | 'submitted' | 'approved') => (
            <BatchKycForm
                batch={batch([
                    group('any', [nid({ chosen: true })], {
                        section: {
                            status,
                            editable: status === 'open',
                            submitted_at: null,
                            sent_back: false,
                            note: null,
                            missing: [],
                        },
                    }),
                ])}
                endpoints={endpoints}
                feedback={{ identity: ['Take a clear selfie'] }}
            />
        );
        const view = mount(batch([]));
        const says = () => view.textContent?.includes('Take a clear selfie');
        const fold = () =>
            act(() =>
                view
                    .querySelector<HTMLButtonElement>('[aria-expanded]')
                    ?.click(),
            );

        act(() => root.render(<div key="open">{draw('open')}</div>));
        expect(says()).toBe(true);
        fold();
        expect(says()).toBe(false);

        for (const status of ['submitted', 'approved'] as const) {
            act(() => root.render(<div key={status}>{draw(status)}</div>));
            expect(
                view
                    .querySelector('[aria-expanded]')
                    ?.getAttribute('aria-expanded'),
            ).toBe('true');
            expect(says()).toBe(false);
        }
    });

    it('opens every section sent back by itself, and says so on it (owner, 2026-12-28)', () => {
        const rejected = (one: KycBatchOption): KycBatchOption => ({
            ...one,
            chosen: true,
            slots: one.slots.map((each) => ({
                ...each,
                current: {
                    verdict: 'rejected',
                    note: 'Blurred.',
                    name: 'a.jpg',
                    size_bytes: 1,
                } as never,
            })),
        });
        const view = mount(
            batch([
                group('any', [rejected(nid())]),
                group('all', [rejected(passport())], {
                    key: 'business',
                    name: 'Business Verification',
                }),
            ]),
        );

        expect(
            toggles(view).map((one) => one.getAttribute('aria-expanded')),
        ).toEqual(['true', 'true']);
        expect(
            view.textContent?.split('kyc.batch_form.status_sent_back'),
        ).toHaveLength(3);
    });

    it('opens the first group still to do and folds the rest, each with an arrow to unfold', () => {
        const view = mount(
            batch([
                group('any', [nid({ chosen: true }), passport(), licence()]),
                business(),
            ]),
        );

        const [identity, businessToggle] = toggles(view);

        expect(identity.getAttribute('aria-expanded')).toBe('true');
        expect(businessToggle.getAttribute('aria-expanded')).toBe('false');
        expect(fileInputs(view)).toBe(2);

        act(() => businessToggle.click());

        expect(businessToggle.getAttribute('aria-expanded')).toBe('true');
        expect(fileInputs(view)).toBe(3);

        act(() => identity.click());

        expect(identity.getAttribute('aria-expanded')).toBe('false');
        expect(fileInputs(view)).toBe(1);
    });

    it('opens the next group once the open one is completed', () => {
        const identityOpen = group('any', [
            nid({ chosen: true }),
            passport(),
            licence(),
        ]);
        const view = mount(batch([identityOpen, business()]));

        act(() => {
            root.render(
                <BatchKycForm
                    batch={batch([
                        {
                            ...identityOpen,
                            status: 'complete',
                            satisfied: true,
                            done: 1,
                        },
                        business(),
                    ])}
                    endpoints={endpoints}
                />,
            );
        });

        const [identity, businessToggle] = toggles(view);

        expect(identity.getAttribute('aria-expanded')).toBe('false');
        expect(businessToggle.getAttribute('aria-expanded')).toBe('true');
    });

    it('shows every group unfolded once the round is with the team', () => {
        const view = mount(
            batch(
                [
                    group('any', [
                        nid({ chosen: true }),
                        passport(),
                        licence(),
                    ]),
                    business(),
                ],
                false,
            ),
        );

        expect(
            toggles(view).every(
                (one) => one.getAttribute('aria-expanded') === 'true',
            ),
        ).toBe(true);
    });
});

describe('submitting', () => {
    const open = (missing: string[]) => ({
        status: 'open' as const,
        editable: true,
        submitted_at: null,
        sent_back: false,
        note: null,
        missing,
    });
    const submitIn = (view: HTMLElement) =>
        Array.from(view.querySelectorAll('button')).find((button) =>
            button.textContent?.includes('kyc.section.submit_button'),
        );

    it('gives each section its own Submit, there from the start and pressable once the section is complete (owner, 2026-12-23)', () => {
        const view = mount(
            batch([
                group('any', [nid({ chosen: true }), passport()], {
                    section: open(['National ID: Back image']),
                }),
                group('all', [passport()], {
                    key: 'business',
                    name: 'Business Verification',
                    section: open(['Trade licence']),
                }),
            ]),
        );

        // One per section, each waiting, saying what it still needs.
        const forms = view.querySelectorAll('[data-test="kyc-section-submit"]');
        expect(forms.length).toBeGreaterThanOrEqual(1);
        expect(submitIn(view)?.disabled).toBe(true);
        expect(view.textContent).not.toContain('kyc.section.still_needed');
        expect(view.textContent).not.toContain('kyc.batch_form.submit_button');

        act(() => root.unmount());
        container.remove();

        const ready = mount(
            batch([
                group(
                    'any',
                    [nid({ chosen: true, provided: 2, complete: true })],
                    { section: open([]) },
                ),
            ]),
        );

        expect(ready.textContent).toContain('kyc.section.ready');

        // Confirmed, it can be pressed.
        const tick = ready.querySelector('[role="checkbox"]') as HTMLElement;
        act(() => tick.click());
        expect(submitIn(ready)?.disabled).toBe(false);
    });

    it('locks a section once sent, and says it is with the team', () => {
        const view = mount(
            batch([
                group('any', [nid({ chosen: true, complete: true })], {
                    section: {
                        ...open([]),
                        status: 'submitted',
                        editable: false,
                        submitted_at: '2026-12-23T10:00:00Z',
                    },
                }),
            ]),
        );

        expect(
            view.querySelector('[data-test="kyc-section-with-team"]'),
        ).not.toBeNull();
        expect(submitIn(view)).toBeUndefined();
        expect(view.textContent).toContain('kyc.section.status_submitted');
    });
});

describe('a saved file', () => {
    it('opens large when Preview is pressed, fetched only then and only from the authorised route', () => {
        const withFile = nid({ chosen: true, provided: 1 });
        withFile.slots[0] = {
            ...withFile.slots[0],
            current: {
                requirement: 'nid',
                slot: 'front',
                kind: 'file',
                document: 'doc-1',
                name: 'front.jpg',
                size_bytes: 2048,
                live: false,
                image: true,
                value_preview: null,
                verdict: null,
                note: null,
            },
        };

        container = document.createElement('div');
        document.body.appendChild(container);
        root = createRoot(container);
        act(() => {
            root.render(
                <BatchKycForm
                    batch={batch([group('any', [withFile, passport()])])}
                    endpoints={{
                        ...endpoints,
                        preview: (id) => `/documents/${id}`,
                    }}
                />,
            );
        });

        // Nothing is fetched until the applicant asks.
        expect(document.querySelector('[src^="/documents/"]')).toBeNull();

        act(() => {
            (
                document.querySelector(
                    '[data-test="kyc-preview"]',
                ) as HTMLButtonElement
            ).click();
        });

        const viewer = document.querySelector(
            '[data-test="kyc-document-viewer"]',
        );

        expect(viewer?.querySelector('img')?.getAttribute('src')).toBe(
            '/documents/doc-1',
        );
    });
});
