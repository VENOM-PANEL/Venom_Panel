import React, { useEffect } from 'react';
import ContentBox from '@/components/elements/ContentBox';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import FlashMessageRender from '@/components/FlashMessageRender';
import PageContentBlock from '@/components/elements/PageContentBlock';
import GreyRowBox from '@/components/elements/GreyRowBox';
import { useSSHKeys } from '@/api/account/ssh-keys';
import { useFlashKey } from '@/plugins/useFlash';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faKey, faTerminal } from '@fortawesome/free-solid-svg-icons';
import { format } from 'date-fns';
import CreateSSHKeyForm from '@/components/dashboard/ssh/CreateSSHKeyForm';
import DeleteSSHKeyButton from '@/components/dashboard/ssh/DeleteSSHKeyButton';
import AccountHeader from '@/components/dashboard/AccountHeader';

export default () => {
    const { clearAndAddHttpError } = useFlashKey('account');
    const { data, isValidating, error } = useSSHKeys({
        revalidateOnMount: true,
        revalidateOnFocus: false,
    });

    useEffect(() => {
        clearAndAddHttpError(error);
    }, [error]);

    return (
        <PageContentBlock title={'SSH Keys'}>
            <FlashMessageRender byKey={'account'} />
            <AccountHeader
                title={'SSH Keys'}
                description={
                    'Public keys authorised for SFTP access to your servers. Private keys never leave your machine.'
                }
                code={'SSH'}
            >
                <p
                    className={
                        'flex items-center gap-2 font-mono text-[10px] uppercase tracking-[0.16em] text-neutral-500'
                    }
                >
                    <FontAwesomeIcon icon={faTerminal} className={'text-venom-400'} />
                    <span className={'text-venom-400'}>{String(data?.length ?? 0).padStart(2, '0')}</span> authorised
                    key{(data?.length ?? 0) === 1 ? '' : 's'}
                </p>
            </AccountHeader>

            <div className={'grid grid-cols-1 gap-6 lg:grid-cols-5'}>
                <div className={'lg:col-span-2'}>
                    <ContentBox title={'Add Public Key'}>
                        <CreateSSHKeyForm />
                    </ContentBox>
                </div>
                <div className={'lg:col-span-3'}>
                    <ContentBox title={'Authorised Keys'}>
                        <SpinnerOverlay visible={!data && isValidating} />
                        {!data || !data.length ? (
                            <div className={'border border-dashed border-white/[0.08] px-4 py-10 text-center'}>
                                <FontAwesomeIcon icon={faKey} className={'text-2xl text-neutral-700'} />
                                <p className={'mt-3 font-mono text-[11px] text-neutral-500'}>
                                    {!data ? 'Reading key store...' : 'No SSH keys exist for this account.'}
                                </p>
                            </div>
                        ) : (
                            <div className={'flex flex-col gap-2'}>
                                {data.map((key, index) => (
                                    <GreyRowBox key={key.fingerprint} $hoverable={false}>
                                        <div
                                            className={
                                                'mr-3 hidden h-8 w-8 flex-shrink-0 items-center justify-center border border-white/[0.07] bg-black/30 font-mono text-[9px] text-neutral-600 sm:flex'
                                            }
                                        >
                                            {String(index + 1).padStart(2, '0')}
                                        </div>
                                        <FontAwesomeIcon icon={faKey} className={'mr-4 text-venom-400'} />
                                        <div className={'min-w-0 flex-1'}>
                                            <p className={'text-sm font-medium break-words text-neutral-100'}>
                                                {key.name}
                                            </p>
                                            <p className={'mt-1 truncate font-mono text-[10px] text-neutral-400'}>
                                                SHA256:{key.fingerprint}
                                            </p>
                                            <p
                                                className={
                                                    'mt-1 font-mono text-[9px] uppercase tracking-wider text-neutral-600'
                                                }
                                            >
                                                Added on:&nbsp;
                                                {format(key.createdAt, 'MMM do, yyyy HH:mm')}
                                            </p>
                                        </div>
                                        <DeleteSSHKeyButton name={key.name} fingerprint={key.fingerprint} />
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
