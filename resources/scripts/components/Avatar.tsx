import React from 'react';
import BoringAvatar, { AvatarProps } from 'boring-avatars';
import { useStoreState } from '@/state/hooks';

const palette = ['#FFAD08', '#EDD75A', '#73B06F', '#0C8F8F', '#587291'];

type Props = Omit<AvatarProps, 'colors'>;

const _Avatar = ({ variant = 'beam', ...props }: AvatarProps) => (
    <BoringAvatar colors={palette} variant={variant} {...props} />
);

const _UserAvatar = ({ variant = 'beam', size, className, ...props }: Omit<Props, 'name'> & { className?: string }) => {
    const uuid = useStoreState((state) => state.user.data?.uuid);
    const avatar = useStoreState((state: any) => state.user.data?.avatar);

    if (avatar) {
        const px = typeof size === 'number' ? `${size}px` : size || '100%';
        return (
            <img
                src={avatar}
                alt={'avatar'}
                className={className}
                style={{ width: px, height: px, objectFit: 'cover', borderRadius: '9999px', display: 'block' }}
            />
        );
    }

    return <BoringAvatar colors={palette} name={uuid || 'system'} variant={variant} size={size} {...props} />;
};

_Avatar.displayName = 'Avatar';
_UserAvatar.displayName = 'Avatar.User';

const Avatar = Object.assign(_Avatar, {
    User: _UserAvatar,
});

export default Avatar;
