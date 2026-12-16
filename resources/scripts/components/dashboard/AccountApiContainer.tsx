import React, { useEffect, useState } from 'react';
import ContentBox from '@/components/elements/ContentBox';
import CreateApiKeyForm from '@/components/dashboard/forms/CreateApiKeyForm';
import getApiKeys, { ApiKey } from '@/api/account/getApiKeys';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faKey, faTrashAlt } from '@fortawesome/free-solid-svg-icons';
import deleteApiKey from '@/api/account/deleteApiKey';
import FlashMessageRender from '@/components/FlashMessageRender';
import { format } from 'date-fns';
import PageContentBlock from '@/components/elements/PageContentBlock';
import GreyRowBox from '@/components/elements/GreyRowBox';
import { Dialog } from '@/components/elements/dialog';
import { useFlashKey } from '@/plugins/useFlash';
import Code from '@/components/elements/Code';
import AccountHeader from '@/components/dashboard/AccountHeader';

export default () => {
    const [deleteIdentifier, setDeleteIdentifier] = useState('');
    const [keys, setKeys] = useState<ApiKey[]>([]);
    const [loading, setLoading] = useState(true);
    const { clearAndAddHttpError } = useFlashKey('account');

    useEffect(() => {
        getApiKeys()
            .then((keys) => setKeys(keys))
            .then(() => setLoading(false))
            .catch((error) => clearAndAddHttpError(error));
    }, []);

    const doDeletion = (identifier: string) => {
        setLoading(true);

        clearAndAddHttpError();
        deleteApiKey(identifier)
            .then(() => setKeys((s) => [...(s || []).filter((key) => key.identifier !== identifier)]))
            .catch((error) => clearAndAddHttpError(error))
            .then(() => {
                setLoading(false);
                setDeleteIdentifier('');
            });
    };

    return (
        <PageContentBlock title={'Account API'}>
            <FlashMessageRender byKey={'account'} />
            <AccountHeader
                title={'API Credentials'}
                description={
                    'Machine credentials for the Venom client API. Every key inherits your account permissions.'
                }
                code={'API'}
            >
                <p className={'font-mono text-[10px] uppercase tracking-[0.16em] text-neutral-500'}>
                    <span className={'text-venom-400'}>{String(keys.length).padStart(2, '0')}</span> active key
                    {keys.length === 1 ? '' : 's'}
                </p>
            </AccountHeader>

            <div className={'grid grid-cols-1 gap-6 lg:grid-cols-5'}>
                <div className={'lg:col-span-2'}>
                    <ContentBox title={'Generate Key'}>
                        <CreateApiKeyForm onKeyCreated={(key) => setKeys((s) => [...s!, key])} />
                    </ContentBox>
                </div>
                <div className={'lg:col-span-3'}>
                    <ContentBox title={'Active Keys'}>
                        <SpinnerOverlay visible={loading} />
                        <Dialog.Confirm
                            title={'Delete API Key'}
                            confirm={'Delete Key'}
                            open={!!deleteIdentifier}
                            onClose={() => setDeleteIdentifier('')}
                            onConfirmed={() => doDeletion(deleteIdentifier)}
                        >
                            All requests using the <Code>{deleteIdentifier}</Code> key will be invalidated.
                        </Dialog.Confirm>
                        {keys.length === 0 ? (
                            <div className={'border border-dashed border-white/[0.08] px-4 py-10 text-center'}>
                                <FontAwesomeIcon icon={faKey} className={'text-2xl text-neutral-700'} />
                                <p className={'mt-3 font-mono text-[11px] text-neutral-500'}>
                                    {loading ? 'Reading key store...' : 'No API keys exist for this account.'}
                                </p>
                            </div>
                        ) : (
                            <div className={'flex flex-col gap-2'}>
                                {keys.map((key, index) => (
                                    <GreyRowBox key={key.identifier} $hoverable={false}>
                                        <div
                                            className={
                                                'mr-3 hidden h-8 w-8 flex-shrink-0 items-center justify-center border border-white/[0.07] bg-black/30 font-mono text-[9px] text-neutral-600 sm:flex'
                                            }
                                        >
                                            {String(index + 1).padStart(2, '0')}
                                        </div>
                                        <FontAwesomeIcon icon={faKey} className={'mr-4 text-venom-400'} />
                                        <div className={'min-w-0 flex-1'}>
                                            <p className={'text-sm break-words text-neutral-100'}>{key.description}</p>
                                            <p
                                                className={
                                                    'mt-0.5 font-mono text-[9px] uppercase tracking-wider text-neutral-500'
                                                }
                                            >
                                                Last used:&nbsp;
                                                {key.lastUsedAt
                                                    ? format(key.lastUsedAt, 'MMM do, yyyy HH:mm')
                                                    : 'Never'}
                                            </p>
                                        </div>
                                        <p className={'ml-4 hidden text-sm lg:block'}>
                                            <code
                                                className={
                                                    'border border-white/[0.07] bg-black/40 px-2 py-1 font-mono text-[10px] text-neutral-300'
                                                }
                                            >
                                                {key.identifier}
                                            </code>
                                        </p>
                                        <button
                                            className={
                                                'ml-4 flex h-8 w-8 items-center justify-center border border-transparent text-sm text-neutral-500 transition-colors hover:border-red-500/25 hover:bg-red-500/[0.07] hover:text-red-400'
                                            }
                                            onClick={() => setDeleteIdentifier(key.identifier)}
                                            aria-label={'Delete API key'}
                                        >
                                            <FontAwesomeIcon icon={faTrashAlt} />
                                        </button>
                                    </GreyRowBox>
                                ))}
                            </div>
                        )}
                    </ContentBox>
                </div>
            </div>
        </PageContentBlock>
    );
};
