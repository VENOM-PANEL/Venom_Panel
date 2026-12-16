import React, { useRef, useState } from 'react';
import TitledGreyBox from '@/components/elements/TitledGreyBox';
import { ServerContext } from '@/state/server';
import http, { httpErrorToHuman } from '@/api/http';
import { Button } from '@/components/elements/button/index';
import Input from '@/components/elements/Input';
import Label from '@/components/elements/Label';

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const background = ServerContext.useStoreState((state) => state.server.data!.background);
    const setServerFromState = ServerContext.useStoreActions((actions) => actions.server.setServerFromState);

    const fileInput = useRef<HTMLInputElement>(null);
    const [url, setUrl] = useState('');
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');

    const apply = (value: string | null) => {
        setServerFromState((server) => ({ ...server, background: value }));
    };

    const save = (form: FormData) => {
        setBusy(true);
        setError('');
        setNotice('');

        http.post(`/api/client/servers/${uuid}/background`, form, {
            headers: { 'Content-Type': 'multipart/form-data' },
        })
            .then(({ data }) => {
                apply(data.background || null);
                setNotice('Background saved. Open the dashboard to see it.');
                setUrl('');
            })
            .catch((err) => setError(httpErrorToHuman(err)))
            .finally(() => {
                setBusy(false);
                if (fileInput.current) fileInput.current.value = '';
            });
    };

    const upload = (file?: File | null) => {
        if (!file) return;
        const form = new FormData();
        form.append('background', file);
        save(form);
    };

    const remove = () => {
        setBusy(true);
        setError('');
        setNotice('');
        http.delete(`/api/client/servers/${uuid}/background`)
            .then(() => {
                apply(null);
                setNotice('Background removed.');
            })
            .catch((err) => setError(httpErrorToHuman(err)))
            .finally(() => setBusy(false));
    };

    return (
        <TitledGreyBox title={'Dashboard Background'} className={'mb-4 sm:mb-5'}>
            <p className={'mb-4 text-sm text-neutral-400'}>
                Put an image behind this server on your dashboard. The card shows only the server name, CPU, RAM and
                disk.
            </p>
            {background ? (
                <div
                    className={'mb-4 h-32 w-full border border-white/10 bg-cover bg-center'}
                    style={{ backgroundImage: `url("${background}")` }}
                />
            ) : (
                <div
                    className={
                        'mb-4 flex h-32 w-full items-center justify-center border border-dashed border-white/10 text-xs uppercase tracking-[0.2em] text-neutral-600'
                    }
                >
                    No background
                </div>
            )}
            <div className={'flex flex-col gap-3 sm:flex-row'}>
                <input
                    ref={fileInput}
                    type={'file'}
                    accept={'image/jpeg,image/png,image/webp,image/gif'}
                    className={'hidden'}
                    onChange={(event) => upload(event.currentTarget.files?.[0])}
                />
                <Button type={'button'} disabled={busy} onClick={() => fileInput.current?.click()}>
                    Upload image
                </Button>
                {background && (
                    <Button.Text type={'button'} variant={Button.Variants.Secondary} disabled={busy} onClick={remove}>
                        Remove
                    </Button.Text>
                )}
            </div>
            <div className={'mt-4'}>
                <Label>Or use an image URL</Label>
                <div className={'flex gap-2'}>
                    <Input
                        type={'url'}
                        value={url}
                        placeholder={'https://example.com/background.jpg'}
                        onChange={(event) => setUrl(event.currentTarget.value)}
                    />
                    <Button.Text
                        type={'button'}
                        variant={Button.Variants.Secondary}
                        disabled={busy || !url}
                        onClick={() => {
                            const form = new FormData();
                            form.append('url', url);
                            save(form);
                        }}
                    >
                        Use URL
                    </Button.Text>
                </div>
            </div>
            {error && <p className={'mt-3 text-xs text-red-400'}>{error}</p>}
            {notice && <p className={'mt-3 text-xs text-venom-300'}>{notice}</p>}
        </TitledGreyBox>
    );
};
