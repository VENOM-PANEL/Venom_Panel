import * as React from 'react';
import { Actions, useStoreActions, useStoreState } from 'easy-peasy';
import { Link } from 'react-router-dom';
import ContentBox from '@/components/elements/ContentBox';
import UpdatePasswordForm from '@/components/dashboard/forms/UpdatePasswordForm';
import UpdateEmailAddressForm from '@/components/dashboard/forms/UpdateEmailAddressForm';
import ConfigureTwoFactorForm from '@/components/dashboard/forms/ConfigureTwoFactorForm';
import PageContentBlock from '@/components/elements/PageContentBlock';
import MessageBox from '@/components/MessageBox';
import AccountHeader from '@/components/dashboard/AccountHeader';
import http from '@/api/http';
import { ApplicationStore } from '@/state';
import { useLocation } from 'react-router-dom';
import { faCamera, faKey, faSave, faShieldAlt, faTerminal, faTrashAlt } from '@fortawesome/free-solid-svg-icons';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { IconDefinition } from '@fortawesome/fontawesome-svg-core';

const SecurityChip = ({
    icon,
    label,
    value,
    ok,
}: {
    icon: IconDefinition;
    label: string;
    value: string;
    ok: boolean;
}) => (
    <div className={'flex items-center gap-3 border border-white/[0.07] bg-black/25 px-3.5 py-2.5'}>
        <FontAwesomeIcon icon={icon} className={ok ? 'text-venom-400' : 'text-amber-400'} />
        <div className={'min-w-0'}>
            <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>{label}</p>
            <p className={'mt-0.5 truncate font-mono text-[11px] text-neutral-200'}>{value}</p>
        </div>
    </div>
);

const MAX_AVATAR_EDGE = 512;

/**
 * Phone cameras and galleries often produce multi-megabyte photos. The avatar
 * is only ever shown at ~96px, so downscale it in the browser before upload.
 * This keeps gallery uploads working even when the original file is huge.
 */
const prepareAvatar = async (file: File): Promise<File> => {
    if (file.type === 'image/gif' || typeof createImageBitmap !== 'function') {
        return file;
    }

    try {
        const bitmap = await createImageBitmap(file);
        const edge = Math.max(bitmap.width, bitmap.height);
        if (edge <= MAX_AVATAR_EDGE && file.size <= 1.5 * 1024 * 1024) {
            bitmap.close?.();

            return file;
        }

        const scale = Math.min(1, MAX_AVATAR_EDGE / edge);
        const canvas = document.createElement('canvas');
        canvas.width = Math.max(1, Math.round(bitmap.width * scale));
        canvas.height = Math.max(1, Math.round(bitmap.height * scale));

        const context = canvas.getContext('2d');
        if (!context) {
            bitmap.close?.();

            return file;
        }

        context.drawImage(bitmap, 0, 0, canvas.width, canvas.height);
        bitmap.close?.();

        const type = file.type === 'image/png' ? 'image/png' : file.type === 'image/webp' ? 'image/webp' : 'image/jpeg';
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, type, 0.9));
        if (!blob) {
            return file;
        }

        const extension = type === 'image/png' ? 'png' : type === 'image/webp' ? 'webp' : 'jpg';

        return new File([blob], `avatar.${extension}`, { type });
    } catch (error) {
        return file;
    }
};

const ProfileCard = () => {
    const user = useStoreState((state: ApplicationStore) => state.user.data);
    const updateUserData = useStoreActions((actions: Actions<ApplicationStore>) => actions.user.updateUserData);
    const input = React.useRef<HTMLInputElement>(null);
    const [firstName, setFirstName] = React.useState(user?.firstName || '');
    const [lastName, setLastName] = React.useState(user?.lastName || '');
    const [busy, setBusy] = React.useState(false);
    const [notice, setNotice] = React.useState<string | null>(null);
    const [error, setError] = React.useState<string | null>(null);

    const upload = async (file?: File) => {
        if (!file) return;
        if (!file.type.startsWith('image/')) {
            setError('Choose a PNG, JPEG, WebP or GIF image.');

            return;
        }

        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const prepared = await prepareAvatar(file);
            if (prepared.size > 4 * 1024 * 1024) {
                setError('That photo is too large. Try a JPEG or PNG under 4 MB.');

                return;
            }

            const form = new FormData();
            form.append('avatar', prepared);
            const { data } = await http.post('/api/client/account/avatar', form);
            updateUserData({ avatar: data.avatar });
            setNotice('Profile photo updated.');
        } catch (exception: any) {
            setError(
                exception?.response?.data?.error ||
                    exception?.response?.data?.errors?.[0]?.detail ||
                    'Could not upload that photo.'
            );
        } finally {
            setBusy(false);
        }
    };

    const saveName = async () => {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            const { data } = await http.put('/api/client/account/profile', {
                first_name: firstName,
                last_name: lastName,
            });
            updateUserData({ firstName: data.first_name, lastName: data.last_name });
            setNotice('Profile name updated.');
        } catch (exception: any) {
            setError(exception?.response?.data?.error || 'Could not update your name.');
        } finally {
            setBusy(false);
        }
    };

    const clearAvatar = async () => {
        setBusy(true);
        setError(null);
        setNotice(null);
        try {
            await http.delete('/api/client/account/avatar');
            updateUserData({ avatar: null });
            setNotice('Profile photo removed.');
        } catch (exception: any) {
            setError(exception?.response?.data?.error || 'Could not remove the photo.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <ContentBox title={'Profile'}>
            <div className={'flex flex-col gap-4 sm:flex-row'}>
                <div className={'flex flex-col items-center gap-2'}>
                    <div
                        className={
                            'flex h-24 w-24 items-center justify-center overflow-hidden border border-venom-500/30 bg-black/50 text-3xl font-bold uppercase text-venom-300'
                        }
                    >
                        {user?.avatar ? (
                            <img src={user.avatar} alt={'avatar'} className={'h-full w-full object-cover'} />
                        ) : (
                            (user?.username || 'V').slice(0, 1)
                        )}
                    </div>
                    <input
                        ref={input}
                        type={'file'}
                        accept={'image/png,image/jpeg,image/webp,image/gif'}
                        className={'hidden'}
                        onChange={(event) => {
                            void upload(event.target.files?.[0]);
                            event.target.value = '';
                        }}
                    />
                    <button
                        type={'button'}
                        disabled={busy}
                        onClick={() => input.current?.click()}
                        className={
                            'border border-white/10 px-2 py-1 text-[9px] uppercase tracking-[0.16em] text-neutral-400 hover:border-venom-500/40 hover:text-venom-300 disabled:opacity-40'
                        }
                    >
                        <FontAwesomeIcon icon={faCamera} className={'mr-1'} /> Upload
                    </button>
                    {user?.avatar ? (
                        <button
                            type={'button'}
                            disabled={busy}
                            onClick={clearAvatar}
                            className={'text-[9px] uppercase tracking-[0.16em] text-neutral-600 hover:text-red-400'}
                        >
                            <FontAwesomeIcon icon={faTrashAlt} className={'mr-1'} /> Remove
                        </button>
                    ) : null}
                </div>
                <div className={'min-w-0 flex-1 space-y-3'}>
                    <div className={'grid gap-2 sm:grid-cols-2'}>
                        <label className={'block'}>
                            <span className={'text-[9px] uppercase tracking-[0.14em] text-neutral-500'}>
                                First name
                            </span>
                            <input
                                type={'text'}
                                value={firstName}
                                maxLength={191}
                                onChange={(event) => setFirstName(event.target.value)}
                                className={
                                    'mt-1 w-full border border-white/10 bg-black/40 px-3 py-2 text-sm text-neutral-100 outline-none focus:border-venom-500/60'
                                }
                            />
                        </label>
                        <label className={'block'}>
                            <span className={'text-[9px] uppercase tracking-[0.14em] text-neutral-500'}>Last name</span>
                            <input
                                type={'text'}
                                value={lastName}
                                maxLength={191}
                                onChange={(event) => setLastName(event.target.value)}
                                className={
                                    'mt-1 w-full border border-white/10 bg-black/40 px-3 py-2 text-sm text-neutral-100 outline-none focus:border-venom-500/60'
                                }
                            />
                        </label>
                    </div>
                    <div className={'flex flex-wrap items-center gap-2'}>
                        <button
                            type={'button'}
                            disabled={busy || !firstName.trim() || !lastName.trim()}
                            onClick={saveName}
                            className={
                                'border border-venom-500/50 bg-venom-500/15 px-3 py-1.5 text-[9px] font-bold uppercase tracking-[0.16em] text-venom-200 hover:bg-venom-500/25 disabled:opacity-40'
                            }
                        >
                            <FontAwesomeIcon icon={faSave} className={'mr-1'} /> Save profile
                        </button>
                        <span className={'text-[10px] text-neutral-600'}>PNG, JPEG, WebP or GIF up to 4 MB.</span>
                    </div>
                    {notice && <p className={'text-[10px] text-venom-300'}>{notice}</p>}
                    {error && <p className={'text-[10px] text-red-400'}>{error}</p>}
                </div>
            </div>
        </ContentBox>
    );
};

export default () => {
    const { state } = useLocation<undefined | { twoFactorRedirect?: boolean }>();
    const user = useStoreState((state: ApplicationStore) => state.user.data);

    return (
        <PageContentBlock title={'Account Overview'}>
            {state?.twoFactorRedirect && (
                <MessageBox title={'2-Factor Required'} type={'error'}>
                    Your account must have two-factor authentication enabled in order to continue.
                </MessageBox>
            )}

            <AccountHeader
                title={'Account'}
                description={'Identity, sign-in security and contact settings for this operator account.'}
                code={'OPERATOR'}
            >
                <div className={'grid gap-2 sm:grid-cols-2 lg:grid-cols-4'}>
                    <SecurityChip
                        icon={faShieldAlt}
                        label={'Two-step'}
                        value={user?.useTotp ? 'enabled' : 'not enabled'}
                        ok={!!user?.useTotp}
                    />
                    <SecurityChip
                        icon={faKey}
                        label={'Root access'}
                        value={user?.rootAdmin ? 'granted' : 'standard'}
                        ok
                    />
                    <Link
                        to={'/account/api'}
                        className={
                            'flex items-center gap-3 border border-white/[0.07] bg-black/25 px-3.5 py-2.5 no-underline transition-colors hover:border-venom-500/30 hover:bg-venom-500/[0.04]'
                        }
                    >
                        <FontAwesomeIcon icon={faKey} className={'text-neutral-500'} />
                        <div>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>
                                API keys
                            </p>
                            <p className={'mt-0.5 font-mono text-[11px] text-neutral-300'}>manage credentials &rarr;</p>
                        </div>
                    </Link>
                    <Link
                        to={'/account/ssh'}
                        className={
                            'flex items-center gap-3 border border-white/[0.07] bg-black/25 px-3.5 py-2.5 no-underline transition-colors hover:border-venom-500/30 hover:bg-venom-500/[0.04]'
                        }
                    >
                        <FontAwesomeIcon icon={faTerminal} className={'text-neutral-500'} />
                        <div>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-600'}>
                                SSH keys
                            </p>
                            <p className={'mt-0.5 font-mono text-[11px] text-neutral-300'}>manage access &rarr;</p>
                        </div>
                    </Link>
                </div>
            </AccountHeader>

            <div className={'mb-6 grid grid-cols-1 gap-6 lg:grid-cols-3'}>
                <div className={'lg:col-span-2'}>
                    <ProfileCard />
                </div>
                <ContentBox title={'Account facts'}>
                    <dl className={'space-y-3 text-xs'}>
                        <div>
                            <dt className={'text-[9px] uppercase tracking-[0.16em] text-neutral-600'}>Username</dt>
                            <dd className={'mt-0.5 font-mono text-neutral-200'}>{user?.username}</dd>
                        </div>
                        <div>
                            <dt className={'text-[9px] uppercase tracking-[0.16em] text-neutral-600'}>Email</dt>
                            <dd className={'mt-0.5 break-all font-mono text-neutral-200'}>{user?.email}</dd>
                        </div>
                        <div>
                            <dt className={'text-[9px] uppercase tracking-[0.16em] text-neutral-600'}>Member since</dt>
                            <dd className={'mt-0.5 font-mono text-neutral-200'}>
                                {user?.createdAt ? new Date(user.createdAt).toLocaleDateString() : '—'}
                            </dd>
                        </div>
                    </dl>
                </ContentBox>
            </div>

            <div className={'mb-3 flex items-center gap-3'}>
                <span className={'text-[9px] font-bold uppercase tracking-[0.3em] text-neutral-500'}>
                    Security settings
                </span>
                <span className={'venom-rule flex-1'} />
                <span className={'font-mono text-[9px] text-neutral-700'}>03 modules</span>
            </div>

            <div className={'grid grid-cols-1 gap-6 lg:grid-cols-3'}>
                <ContentBox title={'Update Password'} showFlashes={'account:password'}>
                    <UpdatePasswordForm />
                </ContentBox>
                <ContentBox title={'Update Email Address'} showFlashes={'account:email'}>
                    <UpdateEmailAddressForm />
                </ContentBox>
                <ContentBox title={'Two-Step Verification'}>
                    <ConfigureTwoFactorForm />
                </ContentBox>
            </div>
        </PageContentBlock>
    );
};
