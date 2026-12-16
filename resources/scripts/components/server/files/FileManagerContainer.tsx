import React, { useEffect } from 'react';
import { httpErrorToHuman } from '@/api/http';
import { CSSTransition } from 'react-transition-group';
import Spinner from '@/components/elements/Spinner';
import FileObjectRow from '@/components/server/files/FileObjectRow';
import FileManagerBreadcrumbs from '@/components/server/files/FileManagerBreadcrumbs';
import { FileObject } from '@/api/server/files/loadDirectory';
import NewDirectoryButton from '@/components/server/files/NewDirectoryButton';
import { NavLink, useLocation } from 'react-router-dom';
import Can from '@/components/elements/Can';
import { ServerError } from '@/components/elements/ScreenBlock';
import tw from 'twin.macro';
import { Button } from '@/components/elements/button/index';
import { ServerContext } from '@/state/server';
import useFileManagerSwr from '@/plugins/useFileManagerSwr';
import FileManagerStatus from '@/components/server/files/FileManagerStatus';
import MassActionsBar from '@/components/server/files/MassActionsBar';
import UploadButton from '@/components/server/files/UploadButton';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import { useStoreActions } from '@/state/hooks';
import ErrorBoundary from '@/components/elements/ErrorBoundary';
import { FileActionCheckbox } from '@/components/server/files/SelectFileCheckbox';
import EmptyState from '@/components/elements/EmptyState';
import { faFolderOpen } from '@fortawesome/free-solid-svg-icons';
import { hashToPath } from '@/helpers';
import style from './style.module.css';

const sortFiles = (files: FileObject[]): FileObject[] => {
    const sortedFiles: FileObject[] = files
        .sort((a, b) => a.name.localeCompare(b.name))
        .sort((a, b) => (a.isFile === b.isFile ? 0 : a.isFile ? 1 : -1));
    return sortedFiles.filter((file, index) => index === 0 || file.name !== sortedFiles[index - 1].name);
};

export default () => {
    const id = ServerContext.useStoreState((state) => state.server.data!.id);
    const { hash } = useLocation();
    const { data: files, error, mutate } = useFileManagerSwr();
    const directory = ServerContext.useStoreState((state) => state.files.directory);
    const clearFlashes = useStoreActions((actions) => actions.flashes.clearFlashes);
    const setDirectory = ServerContext.useStoreActions((actions) => actions.files.setDirectory);

    const setSelectedFiles = ServerContext.useStoreActions((actions) => actions.files.setSelectedFiles);
    const selectedFilesLength = ServerContext.useStoreState((state) => state.files.selectedFiles.length);

    useEffect(() => {
        clearFlashes('files');
        setSelectedFiles([]);
        setDirectory(hashToPath(hash));
    }, [hash]);

    useEffect(() => {
        mutate();
    }, [directory]);

    const onSelectAllClick = (e: React.ChangeEvent<HTMLInputElement>) => {
        setSelectedFiles(e.currentTarget.checked ? files?.map((file) => file.name) || [] : []);
    };

    if (error) {
        return <ServerError message={httpErrorToHuman(error)} onRetry={() => mutate()} />;
    }

    return (
        <ServerContentBlock title={'File Manager'} showFlashKey={'files'}>
            <ErrorBoundary>
                <div className={'mb-4 border border-white/[0.07] bg-[#08110c]'}>
                    <div
                        className={
                            'flex items-center gap-2 border-b border-white/[0.05] px-3 py-1.5 text-[8px] font-bold uppercase tracking-[0.22em]'
                        }
                    >
                        <span className={'border border-venom-500/25 bg-venom-500/[0.08] px-1.5 py-0.5 text-venom-300'}>
                            FS-01
                        </span>
                        <span className={'text-neutral-600'}>Workspace</span>
                        <span className={'venom-rule ml-2 hidden flex-1 sm:block'} />
                        <span className={'ml-auto font-mono text-[8px] tracking-normal text-neutral-700'}>
                            {files ? `${files.length} objects` : 'syncing'}
                        </span>
                    </div>
                    <div className={'flex flex-col gap-3 p-3 lg:flex-row lg:items-center'}>
                        <FileManagerBreadcrumbs
                            renderLeft={
                                <FileActionCheckbox
                                    type={'checkbox'}
                                    css={tw`mr-3`}
                                    checked={selectedFilesLength === (files?.length === 0 ? -1 : files?.length)}
                                    onChange={onSelectAllClick}
                                />
                            }
                        />
                        <Can action={'file.create'}>
                            <div className={style.manager_actions}>
                                <FileManagerStatus />
                                <NewDirectoryButton />
                                <UploadButton />
                                <NavLink to={`/server/${id}/files/new${window.location.hash}`}>
                                    <Button>New File</Button>
                                </NavLink>
                            </div>
                        </Can>
                    </div>
                </div>
            </ErrorBoundary>
            {!files ? (
                <Spinner size={'large'} centered />
            ) : (
                <>
                    {!files.length ? (
                        <EmptyState
                            icon={faFolderOpen}
                            title={'This directory is empty'}
                            description={'Upload files, create a folder, or start a new file to get going.'}
                        />
                    ) : (
                        <CSSTransition classNames={'fade'} timeout={150} appear in>
                            <div>
                                {files.length > 250 && (
                                    <div
                                        className={
                                            'mb-3 border border-amber-400/30 bg-amber-400/[0.07] p-3 text-sm text-amber-200'
                                        }
                                    >
                                        This directory is too large to display in the browser, limiting the output to
                                        the first 250 files.
                                    </div>
                                )}
                                <div className={'overflow-hidden border border-white/[0.07] bg-[#060b08]'}>
                                    <div
                                        className={
                                            'hidden items-center gap-2 border-b border-white/[0.06] px-3 py-2 text-[8px] font-bold uppercase tracking-[0.22em] text-neutral-700 sm:flex'
                                        }
                                    >
                                        <span className={'w-4'} />
                                        <span className={'w-7'} />
                                        <span className={'flex-1'}>Name</span>
                                        <span className={'w-24 text-right'}>Size</span>
                                        <span className={'w-40 text-right'}>Modified</span>
                                        <span className={'w-6'} />
                                    </div>
                                    {sortFiles(files.slice(0, 250)).map((file) => (
                                        <FileObjectRow key={file.key} file={file} />
                                    ))}
                                </div>
                                <MassActionsBar />
                            </div>
                        </CSSTransition>
                    )}
                </>
            )}
        </ServerContentBlock>
    );
};
