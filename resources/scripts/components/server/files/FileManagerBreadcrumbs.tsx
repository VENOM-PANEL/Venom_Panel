import React, { useEffect, useState } from 'react';
import { ServerContext } from '@/state/server';
import { NavLink, useLocation } from 'react-router-dom';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faHome } from '@fortawesome/free-solid-svg-icons';
import { encodePathSegments, hashToPath } from '@/helpers';
import tw from 'twin.macro';

interface Props {
    renderLeft?: JSX.Element;
    withinFileEditor?: boolean;
    isNewFile?: boolean;
}

const crumbClass =
    'truncate border border-white/[0.06] bg-black/30 px-2 py-1 font-mono text-[10px] no-underline transition-colors';

export default ({ renderLeft, withinFileEditor, isNewFile }: Props) => {
    const [file, setFile] = useState<string | null>(null);
    const id = ServerContext.useStoreState((state) => state.server.data!.id);
    const directory = ServerContext.useStoreState((state) => state.files.directory);
    const { hash } = useLocation();

    useEffect(() => {
        const path = hashToPath(hash);

        if (withinFileEditor && !isNewFile) {
            const name = path.split('/').pop() || null;
            setFile(name);
        }
    }, [withinFileEditor, isNewFile, hash]);

    const breadcrumbs = (): { name: string; path?: string }[] =>
        directory
            .split('/')
            .filter((directory) => !!directory)
            .map((directory, index, dirs) => {
                if (!withinFileEditor && index === dirs.length - 1) {
                    return { name: directory };
                }

                return { name: directory, path: `/${dirs.slice(0, index + 1).join('/')}` };
            });

    return (
        <div className={'flex min-w-0 flex-1 items-center gap-1 overflow-x-auto'}>
            {renderLeft || <div css={tw`w-3`} />}
            <NavLink
                to={`/server/${id}/files`}
                className={`${crumbClass} flex flex-shrink-0 items-center gap-1.5 border-venom-500/20 bg-venom-500/[0.07] text-venom-300 hover:bg-venom-500/[0.12]`}
            >
                <FontAwesomeIcon icon={faHome} className={'text-[10px]'} />
                container
            </NavLink>
            {breadcrumbs().map((crumb, index) =>
                crumb.path ? (
                    <React.Fragment key={index}>
                        <span className={'flex-shrink-0 text-neutral-700'}>/</span>
                        <NavLink
                            to={`/server/${id}/files#${encodePathSegments(crumb.path)}`}
                            className={`${crumbClass} bg-white/[0.04] text-neutral-300 hover:bg-white/[0.07] hover:text-venom-300`}
                        >
                            {crumb.name}
                        </NavLink>
                    </React.Fragment>
                ) : (
                    <span key={index} className={`${crumbClass} text-venom-300`}>
                        {crumb.name}
                    </span>
                )
            )}
            {file && (
                <React.Fragment>
                    <span className={'flex-shrink-0 text-neutral-700'}>/</span>
                    <span className={`${crumbClass} text-venom-300`}>{file}</span>
                </React.Fragment>
            )}
        </div>
    );
};
