import DetailList, { DetailItem } from '@/components/detail-list';
import SectionCard from '@/components/section-card';
import StatusPill from '@/components/status-pill';
import { useTranslation } from '@/hooks/use-translation';

type Counted = { on_r2: number; on_server: number };

export type FilesKept = Counted & {
    kinds: (Counted & { kind: string })[];
    /** Copies of moved files the last hourly look left on this server. */
    copies: { left: number; checked_at: string } | null;
    /** Whether this machine keeps no uploads, so what is here leaves by itself. */
    leaves_itself: boolean;
};

/**
 * Where uploaded files are today, so nobody has to take it on trust: a private
 * file opens at Banij's own address, which looks like the server keeping it.
 */
export default function FilesCard({ files }: { files: FilesKept }) {
    const { t, locale } = useTranslation();
    const words = ({ on_r2, on_server }: Counted) =>
        [
            t('storage_settings.files.on_r2', {
                count: on_r2.toLocaleString(locale),
            }),
            ...(on_server > 0
                ? [
                      t('storage_settings.files.on_server', {
                          count: on_server.toLocaleString(locale),
                      }),
                  ]
                : []),
        ].join(' · ');

    return (
        <SectionCard
            title={t('storage_settings.files.title')}
            description={t('storage_settings.files.description')}
            actions={
                <StatusPill
                    tone={files.on_server === 0 ? 'success' : 'warning'}
                    label={
                        files.on_server === 0
                            ? t('storage_settings.files.all_on_r2')
                            : t('storage_settings.files.some_on_server', {
                                  count: files.on_server.toLocaleString(locale),
                              })
                    }
                />
            }
        >
            <DetailList>
                {files.kinds.map((kind) => (
                    <DetailItem
                        key={kind.kind}
                        label={t(`storage_settings.files.kinds.${kind.kind}`)}
                    >
                        {words(kind)}
                    </DetailItem>
                ))}
                <DetailItem label={t('storage_settings.files.total')}>
                    <strong>{words(files)}</strong>
                </DetailItem>
            </DetailList>
            {files.leaves_itself && (
                <p className="text-muted-foreground mt-4 text-sm">
                    {t('storage_settings.files.moves_itself')}
                    {files.copies &&
                        ` ${t('storage_settings.files.copies', {
                            count: files.copies.left.toLocaleString(locale),
                            time: new Date(
                                files.copies.checked_at,
                            ).toLocaleString(locale),
                        })}`}
                </p>
            )}
        </SectionCard>
    );
}
