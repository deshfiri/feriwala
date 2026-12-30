import { Form, Head } from '@inertiajs/react';
import { useState } from 'react';
import {
    MessageSquareQuote,
    Pencil,
    Trash2,
    Users,
    User,
} from '@/components/icons';
import ConfirmButton from '@/components/confirm/confirm-button';
import FormField from '@/components/forms/form-field';
import NativeSelect from '@/components/forms/native-select';
import SubmitButton from '@/components/forms/submit-button';
import Textarea from '@/components/forms/textarea';
import PageContainer from '@/components/page-container';
import PageHeader from '@/components/page-header';
import SectionCard from '@/components/section-card';
import EmptyState from '@/components/states/empty-state';
import type { SavedReply } from '@/components/support/saved-reply-composer';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import PagedList from '@/components/paged-list';
import { useTranslation } from '@/hooks/use-translation';
import SupportSavedReplyController from '@/actions/App/Http/Controllers/Admin/SupportSavedReplyController';
import { index as supportIndex } from '@/routes/admin/support';

type Props = {
    team: SavedReply[];
    mine: SavedReply[];
    can: { manage_team: boolean };
};

const PLACEHOLDERS = [
    'partner',
    'owner',
    'ticket',
    'subject',
    'agent',
] as const;

/**
 * Saved replies: messages written once and sent again from a ticket's reply
 * box by typing "/" and picking one. The team's are shared with every agent;
 * an agent's own are theirs alone.
 */
export default function SavedReplies({ team, mine, can }: Props) {
    const { t } = useTranslation();

    return (
        <>
            <Head title={t('support.saved_replies.title')} />

            <PageContainer width="narrow">
                <PageHeader
                    title={t('support.saved_replies.title')}
                    back={{
                        href: supportIndex(),
                        label: t('support.back_queue'),
                    }}
                />

                <SectionCard
                    title={t('support.saved_replies.how_title')}
                    description={t('support.saved_replies.how_help')}
                >
                    <div className="flex flex-wrap gap-2">
                        {PLACEHOLDERS.map((key) => (
                            <span
                                key={key}
                                className="bg-muted inline-flex items-center gap-1.5 rounded-md border px-2 py-1 text-xs"
                            >
                                <code className="font-mono">{`{${key}}`}</code>
                                <span className="text-muted-foreground">
                                    {t(
                                        `support.saved_replies.placeholders.${key}`,
                                    )}
                                </span>
                            </span>
                        ))}
                    </div>
                </SectionCard>

                <SectionCard title={t('support.saved_replies.add')}>
                    <ReplyEditor canManageTeam={can.manage_team} />
                </SectionCard>

                <ReplyList
                    title={t('support.saved_replies.team')}
                    description={t('support.saved_replies.team_help')}
                    icon={Users}
                    replies={team}
                    editable={can.manage_team}
                    pageKey="team_page"
                />

                <ReplyList
                    title={t('support.saved_replies.mine')}
                    description={t('support.saved_replies.mine_help')}
                    icon={User}
                    replies={mine}
                    editable
                    pageKey="mine_page"
                />
            </PageContainer>
        </>
    );
}

function ReplyList({
    title,
    description,
    icon: Icon,
    replies,
    editable,
    pageKey,
}: {
    title: string;
    description: string;
    icon: typeof Users;
    replies: SavedReply[];
    editable: boolean;
    /** The address's name for this list's page. */
    pageKey: string;
}) {
    const { t } = useTranslation();
    const [editing, setEditing] = useState<string | null>(null);

    return (
        <SectionCard
            title={title}
            description={description}
            leading={
                <Icon
                    className="text-muted-foreground size-5"
                    aria-hidden="true"
                />
            }
            contentClassName="p-0"
        >
            {replies.length === 0 ? (
                <EmptyState
                    icon={MessageSquareQuote}
                    title={t('support.saved_replies.empty')}
                />
            ) : (
                <PagedList items={replies} pageKey={pageKey}>
                    {(rows) => (
                        <ul className="divide-y">
                            {rows.map((reply) => (
                                <li
                                    key={reply.id}
                                    className="px-4 py-4 sm:px-5"
                                >
                                    {editing === reply.id ? (
                                        <ReplyEditor
                                            reply={reply}
                                            canManageTeam={false}
                                            onDone={() => setEditing(null)}
                                        />
                                    ) : (
                                        <div className="flex items-start gap-3">
                                            <div className="grid min-w-0 flex-1 gap-1">
                                                <p className="flex flex-wrap items-center gap-2 text-sm font-medium">
                                                    {reply.title}
                                                    <code className="bg-muted text-muted-foreground rounded px-1.5 py-0.5 font-mono text-xs">
                                                        /{reply.shortcut}
                                                    </code>
                                                </p>
                                                <p className="text-muted-foreground line-clamp-3 text-sm whitespace-pre-wrap">
                                                    {reply.body}
                                                </p>
                                            </div>
                                            {editable && (
                                                <div className="flex shrink-0 gap-1">
                                                    <Button
                                                        type="button"
                                                        variant="ghost"
                                                        size="icon"
                                                        className="size-8"
                                                        aria-label={`${t('support.saved_replies.edit')}: ${reply.title}`}
                                                        onClick={() =>
                                                            setEditing(reply.id)
                                                        }
                                                    >
                                                        <Pencil className="size-4" />
                                                    </Button>
                                                    <Form
                                                        {...SupportSavedReplyController.destroy.form(
                                                            reply.id,
                                                        )}
                                                        options={{
                                                            preserveScroll: true,
                                                        }}
                                                    >
                                                        {({ processing }) => (
                                                            <ConfirmButton
                                                                type="submit"
                                                                variant="ghost"
                                                                size="icon"
                                                                className="text-muted-foreground hover:text-danger size-8"
                                                                disabled={
                                                                    processing
                                                                }
                                                                aria-label={`${t('support.saved_replies.delete')}: ${reply.title}`}
                                                                confirm={{
                                                                    confirmLabel:
                                                                        t(
                                                                            'support.saved_replies.delete',
                                                                        ),
                                                                }}
                                                            >
                                                                <Trash2 className="size-4" />
                                                            </ConfirmButton>
                                                        )}
                                                    </Form>
                                                </div>
                                            )}
                                        </div>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </PagedList>
            )}
        </SectionCard>
    );
}

/** Adding a saved reply, or changing one. */
function ReplyEditor({
    reply,
    canManageTeam,
    onDone,
}: {
    reply?: SavedReply;
    canManageTeam: boolean;
    onDone?: () => void;
}) {
    const { t } = useTranslation();
    const [key, setKey] = useState(0);
    const form = reply
        ? SupportSavedReplyController.update.form(reply.id)
        : SupportSavedReplyController.store.form();

    return (
        <Form
            key={key}
            {...form}
            options={{ preserveScroll: true }}
            onSuccess={() => {
                setKey((current) => current + 1);
                onDone?.();
            }}
            className="grid gap-4"
        >
            {({ errors, processing }) => (
                <>
                    <div className="grid gap-4 sm:grid-cols-[minmax(0,1fr)_12rem]">
                        <FormField
                            label={t('support.saved_replies.fields.title')}
                            error={errors.title}
                            required
                        >
                            {(field) => (
                                <Input
                                    {...field}
                                    name="title"
                                    maxLength={120}
                                    defaultValue={reply?.title}
                                    required
                                    placeholder={t('placeholder.saved_reply')}
                                />
                            )}
                        </FormField>
                        <FormField
                            label={t('support.saved_replies.fields.shortcut')}
                            hint={t(
                                'support.saved_replies.fields.shortcut_hint',
                            )}
                            error={errors.shortcut}
                            required
                        >
                            {(field) => (
                                // The "/" is as tall as the field beside it,
                                // which is taller on a phone.
                                <div className="flex items-stretch">
                                    <span className="bg-muted text-muted-foreground flex items-center rounded-l-md border border-r-0 px-2 font-mono text-sm">
                                        /
                                    </span>
                                    <Input
                                        {...field}
                                        name="shortcut"
                                        maxLength={32}
                                        defaultValue={reply?.shortcut}
                                        pattern="[a-z0-9][a-z0-9\-]*"
                                        autoComplete="off"
                                        className="rounded-l-none font-mono"
                                        required
                                        placeholder="on-the-way"
                                    />
                                </div>
                            )}
                        </FormField>
                    </div>

                    <FormField
                        label={t('support.saved_replies.fields.body')}
                        error={errors.body}
                        required
                    >
                        {(field) => (
                            <Textarea
                                {...field}
                                name="body"
                                rows={4}
                                maxLength={5000}
                                defaultValue={reply?.body}
                                placeholder={t(
                                    'support.saved_replies.fields.body_placeholder',
                                )}
                                required
                            />
                        )}
                    </FormField>

                    {/* On a phone the choice and the buttons each take a full row. */}
                    <div className="flex flex-wrap items-end justify-between gap-3">
                        {canManageTeam && !reply ? (
                            <FormField
                                label={t('support.saved_replies.fields.scope')}
                                className="max-sm:w-full"
                            >
                                {(field) => (
                                    <NativeSelect
                                        {...field}
                                        name="scope"
                                        defaultValue="mine"
                                        className="sm:w-56"
                                    >
                                        <option value="mine">
                                            {t(
                                                'support.saved_replies.scope_mine',
                                            )}
                                        </option>
                                        <option value="team">
                                            {t(
                                                'support.saved_replies.scope_team',
                                            )}
                                        </option>
                                    </NativeSelect>
                                )}
                            </FormField>
                        ) : (
                            <span className="max-sm:hidden" />
                        )}
                        <div className="flex gap-2 max-sm:w-full max-sm:*:flex-1">
                            {onDone && (
                                <Button
                                    type="button"
                                    variant="ghost"
                                    onClick={onDone}
                                >
                                    {t('common.actions.cancel')}
                                </Button>
                            )}
                            <SubmitButton processing={processing}>
                                {reply
                                    ? t('support.saved_replies.save')
                                    : t('support.saved_replies.add_button')}
                            </SubmitButton>
                        </div>
                    </div>
                </>
            )}
        </Form>
    );
}

SavedReplies.layout = {
    breadcrumbs: [{ title: 'nav.support_tickets', href: supportIndex() }],
};
