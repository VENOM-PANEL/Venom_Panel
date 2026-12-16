import React, { useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faSearch } from '@fortawesome/free-solid-svg-icons';
import useEventListener from '@/plugins/useEventListener';
import SearchModal from '@/components/dashboard/search/SearchModal';
import classNames from 'classnames';

export default ({ compact = false, rail = false }: { compact?: boolean; rail?: boolean }) => {
    const [visible, setVisible] = useState(false);

    useEventListener('keydown', (e: KeyboardEvent) => {
        if (['input', 'textarea'].indexOf(((e.target as HTMLElement).tagName || 'input').toLowerCase()) < 0) {
            if (!visible && (e.metaKey || e.ctrlKey) && e.key.toLowerCase() === 'k') {
                e.preventDefault();
                setVisible(true);
            }
        }
    });

    return (
        <>
            {visible && <SearchModal appear visible={visible} onDismissed={() => setVisible(false)} />}
            <button
                type={'button'}
                onClick={() => setVisible(true)}
                title={'Search (Ctrl/Cmd + K)'}
                className={classNames(
                    rail
                        ? 'group relative flex w-full flex-col items-center justify-center py-2.5'
                        : compact
                        ? 'mobile-rail-link'
                        : 'navigation-link'
                )}
            >
                <span
                    className={classNames(
                        rail &&
                            'flex h-9 w-9 items-center justify-center text-[15px] text-neutral-500 transition-colors duration-150 group-hover:text-neutral-100'
                    )}
                    style={rail ? { clipPath: 'polygon(0 0, 100% 0, 100% 70%, 70% 100%, 0 100%)' } : undefined}
                >
                    <FontAwesomeIcon icon={faSearch} />
                </span>
                {rail && (
                    <span
                        className={
                            'mt-1 text-[8px] font-semibold uppercase tracking-[0.18em] text-neutral-600 group-hover:text-neutral-400'
                        }
                    >
                        Search
                    </span>
                )}
            </button>
        </>
    );
};
