import React, { useEffect, useMemo, useRef, useState } from 'react';
import { ITerminalOptions, Terminal } from 'xterm';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import { faCheckCircle, faMagic, faTimes, faTimesCircle } from '@fortawesome/free-solid-svg-icons';
import { FitAddon } from 'xterm-addon-fit';
import { SearchAddon } from 'xterm-addon-search';
import { SearchBarAddon } from 'xterm-addon-search-bar';
import { WebLinksAddon } from 'xterm-addon-web-links';
import { Unicode11Addon } from 'xterm-addon-unicode11';
import { ScrollDownHelperAddon } from '@/plugins/XtermScrollDownHelperAddon';
import SpinnerOverlay from '@/components/elements/SpinnerOverlay';
import { ServerContext } from '@/state/server';
import { usePermissions } from '@/plugins/usePermissions';
import useEventListener from '@/plugins/useEventListener';
import { debounce } from 'debounce';
import { usePersistedState } from '@/plugins/usePersistedState';
import { SocketEvent, SocketRequest } from '@/components/server/events';
import Markdown from '@/components/server/ai/Markdown';
import { AiAction, diagnoseServer } from '@/api/server/ai';
import { httpErrorToHuman } from '@/api/http';
import classNames from 'classnames';

import 'xterm/css/xterm.css';
import styles from './style.module.css';

const theme = {
    background: '#040706',
    foreground: '#cfe3d4',
    cursor: '#8ce600',
    cursorAccent: '#040706',
    black: '#040706',
    red: '#f87171',
    green: '#8ce600',
    yellow: '#fbbf24',
    blue: '#60a5fa',
    magenta: '#c084fc',
    cyan: '#2dd4bf',
    white: '#e9f1e7',
    brightBlack: '#5b6b60',
    brightRed: '#fca5a5',
    brightGreen: '#c8ff7a',
    brightYellow: '#fde68a',
    brightBlue: '#93c5fd',
    brightMagenta: '#e9d5ff',
    brightCyan: '#99f6e4',
    brightWhite: '#f6faf5',
    selection: 'rgba(140, 230, 0, 0.25)',
};

const terminalProps: ITerminalOptions = {
    disableStdin: true,
    cursorStyle: 'underline',
    allowTransparency: true,
    fontSize: 12,
    fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, monospace',
    rows: 30,
    theme: theme,
};

export default () => {
    const TERMINAL_PRELUDE = '\u001b[1m\u001b[33mroot@venom~ \u001b[0m';
    const ref = useRef<HTMLDivElement>(null);
    const terminal = useMemo(() => new Terminal({ ...terminalProps }), []);
    const fitAddon = new FitAddon();
    const searchAddon = new SearchAddon();
    const searchBar = new SearchBarAddon({ searchAddon });
    const webLinksAddon = new WebLinksAddon();
    const unicode11Addon = new Unicode11Addon();
    const scrollDownHelperAddon = new ScrollDownHelperAddon();
    const { connected, instance } = ServerContext.useStoreState((state) => state.socket);
    const [canSendCommands] = usePermissions(['control.console']);
    const serverId = ServerContext.useStoreState((state) => state.server.data!.id);
    const serverUuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const isTransferring = ServerContext.useStoreState((state) => state.server.data!.isTransferring);
    const [history, setHistory] = usePersistedState<string[]>(`${serverId}:command_history`, []);
    const [historyIndex, setHistoryIndex] = useState(-1);
    const [diagnosing, setDiagnosing] = useState(false);
    const [diagnosis, setDiagnosis] = useState<{ message: string; actions: AiAction[]; error?: boolean } | null>(null);
    // SearchBarAddon has hardcoded z-index: 999 :(
    const zIndex = `
    .xterm-search-bar__addon {
        z-index: 10;
    }`;

    const handleConsoleOutput = (line: string, prelude = false) =>
        terminal.writeln((prelude ? TERMINAL_PRELUDE : '') + line.replace(/(?:\r\n|\r|\n)$/im, '') + '\u001b[0m');

    const handleTransferStatus = (status: string) => {
        switch (status) {
            // Sent by either the source or target node if a failure occurs.
            case 'failure':
                terminal.writeln(TERMINAL_PRELUDE + 'Transfer has failed.\u001b[0m');
                return;
        }
    };

    const handleDaemonErrorOutput = (line: string) =>
        terminal.writeln(
            TERMINAL_PRELUDE + '\u001b[1m\u001b[41m' + line.replace(/(?:\r\n|\r|\n)$/im, '') + '\u001b[0m'
        );

    const handlePowerChangeEvent = (state: string) =>
        terminal.writeln(TERMINAL_PRELUDE + 'Server marked as ' + state + '...\u001b[0m');

    const handleCommandKeyDown = (e: React.KeyboardEvent<HTMLInputElement>) => {
        if (e.key === 'ArrowUp') {
            const newIndex = Math.min(historyIndex + 1, history!.length - 1);

            setHistoryIndex(newIndex);
            e.currentTarget.value = history![newIndex] || '';

            // By default up arrow will also bring the cursor to the start of the line,
            // so we'll preventDefault to keep it at the end.
            e.preventDefault();
        }

        if (e.key === 'ArrowDown') {
            const newIndex = Math.max(historyIndex - 1, -1);

            setHistoryIndex(newIndex);
            e.currentTarget.value = history![newIndex] || '';
        }

        const command = e.currentTarget.value;
        if (e.key === 'Enter' && command.length > 0) {
            setHistory((prevHistory) => [command, ...prevHistory!].slice(0, 32));
            setHistoryIndex(-1);

            instance && instance.send('send command', command);
            e.currentTarget.value = '';
        }
    };

    const runDiagnosis = async () => {
        if (diagnosing) {
            return;
        }

        setDiagnosing(true);
        setDiagnosis(null);

        try {
            // Send the live xterm buffer so the assistant sees the same output
            // the user is looking at, even when no log file has been written.
            const buffer = terminal.buffer.active;
            const lines: string[] = [];
            const start = Math.max(0, buffer.length - 400);
            for (let i = start; i < buffer.length; i++) {
                const line = buffer.getLine(i);
                if (line) {
                    lines.push(line.translateToString(true));
                }
            }

            const result = await diagnoseServer(serverUuid, lines.join('\n').slice(-60000));
            setDiagnosis({ message: result.message, actions: result.actions || [] });
        } catch (error) {
            setDiagnosis({ message: httpErrorToHuman(error), actions: [], error: true });
        } finally {
            setDiagnosing(false);
        }
    };

    useEffect(() => {
        if (connected && ref.current && !terminal.element) {
            terminal.loadAddon(fitAddon);
            terminal.loadAddon(searchAddon);
            terminal.loadAddon(searchBar);
            terminal.loadAddon(webLinksAddon);
            terminal.loadAddon(unicode11Addon);
            terminal.loadAddon(scrollDownHelperAddon);

            terminal.open(ref.current);

            // Activate Unicode 11 for proper emoji and special character width handling
            terminal.unicode.activeVersion = '11';

            fitAddon.fit();
            searchBar.addNewStyle(zIndex);

            // Add support for capturing keys
            terminal.attachCustomKeyEventHandler((e: KeyboardEvent) => {
                if ((e.ctrlKey || e.metaKey) && e.key === 'c') {
                    document.execCommand('copy');
                    return false;
                } else if ((e.ctrlKey || e.metaKey) && e.key === 'f') {
                    e.preventDefault();
                    searchBar.show();
                    return false;
                } else if (e.key === 'Escape') {
                    searchBar.hidden();
                }
                return true;
            });
        }
    }, [terminal, connected]);

    useEventListener(
        'resize',
        debounce(() => {
            if (terminal.element) {
                fitAddon.fit();
            }
        }, 100)
    );

    useEffect(() => {
        const listeners: Record<string, (s: string) => void> = {
            [SocketEvent.STATUS]: handlePowerChangeEvent,
            [SocketEvent.CONSOLE_OUTPUT]: handleConsoleOutput,
            [SocketEvent.INSTALL_OUTPUT]: handleConsoleOutput,
            [SocketEvent.TRANSFER_LOGS]: handleConsoleOutput,
            [SocketEvent.TRANSFER_STATUS]: handleTransferStatus,
            [SocketEvent.DAEMON_MESSAGE]: (line) => handleConsoleOutput(line, true),
            [SocketEvent.DAEMON_ERROR]: handleDaemonErrorOutput,
        };

        if (connected && instance) {
            // Do not clear the console if the server is being transferred.
            if (!isTransferring) {
                terminal.clear();
            }

            Object.keys(listeners).forEach((key: string) => {
                instance.addListener(key, listeners[key]);
            });
            instance.send(SocketRequest.SEND_LOGS);
        }

        return () => {
            if (instance) {
                Object.keys(listeners).forEach((key: string) => {
                    instance.removeListener(key, listeners[key]);
                });
            }
        };
    }, [connected, instance]);

    return (
        <div className={'venom-panel venom-clip overflow-hidden'}>
            <div
                className={
                    'flex items-center justify-between gap-3 border-b border-white/[0.07] bg-black/30 px-4 py-2.5'
                }
            >
                <div className={'flex items-center gap-2.5'}>
                    <span
                        className={
                            'flex h-5 items-center border border-venom-500/30 bg-venom-500/10 px-1.5 font-mono text-[8px] font-bold uppercase tracking-[0.16em] text-venom-300'
                        }
                    >
                        TTY-01
                    </span>
                    <span
                        className={'font-header text-[10px] font-semibold uppercase tracking-[0.24em] text-neutral-300'}
                    >
                        Live terminal
                    </span>
                    <span className={'hidden font-mono text-[9px] text-neutral-700 sm:inline'}>/dev/venom</span>
                </div>
                <div className={'flex items-center gap-3'}>
                    <span
                        className={classNames(
                            'flex items-center gap-1.5 border px-1.5 py-0.5 text-[8px] font-bold uppercase tracking-[0.18em]',
                            connected
                                ? 'border-venom-500/30 bg-venom-500/[0.08] text-venom-300'
                                : 'border-red-500/30 bg-red-500/[0.08] text-red-300'
                        )}
                    >
                        <span
                            className={classNames(
                                'h-1 w-1 rounded-full',
                                connected ? 'animate-pulse bg-venom-500' : 'bg-red-500'
                            )}
                        />
                        {connected ? 'Live' : 'Offline'}
                    </span>
                    {canSendCommands && (
                        <span className={'hidden font-mono text-[9px] text-neutral-700 sm:inline'}>
                            ctrl+f / search
                        </span>
                    )}
                </div>
            </div>
            <div className={'relative'}>
                <SpinnerOverlay visible={!connected} size={'large'} />
                <div className={classNames(styles.container, 'h-[22rem] sm:h-[26rem] xl:h-[30rem]')}>
                    <div className={'h-full'}>
                        <div id={styles.terminal} ref={ref} />
                    </div>
                </div>
                {canSendCommands && (
                    <div className={'relative flex items-center border-t border-white/[0.07] bg-[#060b08] px-3 py-2'}>
                        <span className={'font-mono text-[11px] text-venom-400'}>venom</span>
                        <span className={'font-mono text-[11px] text-neutral-600'}>@node</span>
                        <span className={'ml-1 mr-2 font-mono text-[11px] text-neutral-600'}>:~$</span>
                        <input
                            className={
                                'w-full bg-transparent py-1 font-mono text-sm text-neutral-100 outline-none placeholder:text-neutral-700'
                            }
                            type={'text'}
                            placeholder={'send a command to the server...'}
                            aria-label={'Console command input.'}
                            disabled={!instance || !connected}
                            onKeyDown={handleCommandKeyDown}
                            autoCorrect={'off'}
                            autoCapitalize={'none'}
                        />
                        <span
                            className={
                                'hidden flex-shrink-0 font-mono text-[8px] uppercase tracking-[0.2em] text-neutral-700 sm:block'
                            }
                        >
                            enter &crarr;
                        </span>
                        <button
                            type={'button'}
                            onClick={runDiagnosis}
                            disabled={diagnosing}
                            title={'Ask Venom AI to inspect the console and logs, find the bug or crash, and fix it'}
                            className={
                                'ml-2 flex flex-shrink-0 items-center gap-1.5 border border-venom-500/30 bg-venom-500/[0.08] px-2.5 py-1.5 font-mono text-[9px] font-bold uppercase tracking-[0.14em] text-venom-200 transition hover:bg-venom-500/15 disabled:cursor-wait disabled:opacity-50'
                            }
                        >
                            <FontAwesomeIcon icon={faMagic} spin={diagnosing} />
                            <span className={'hidden sm:inline'}>{diagnosing ? 'Diagnosing' : 'Detect & Fix'}</span>
                        </button>
                    </div>
                )}
                {diagnosis && (
                    <div className={'border-t border-white/[0.07] bg-[#08110c] px-4 py-3'}>
                        <div className={'mb-2 flex items-center justify-between gap-3'}>
                            <div
                                className={
                                    'flex items-center gap-2 font-header text-[10px] font-semibold uppercase tracking-[0.2em] text-neutral-300'
                                }
                            >
                                <FontAwesomeIcon icon={faMagic} className={'text-venom-400'} />
                                Venom AI diagnosis
                                {!diagnosing && !diagnosis.error && (
                                    <span
                                        className={'font-mono text-[8px] font-normal tracking-[0.12em] text-venom-400'}
                                    >
                                        complete
                                    </span>
                                )}
                            </div>
                            <button
                                type={'button'}
                                onClick={() => setDiagnosis(null)}
                                className={
                                    'flex h-6 w-6 items-center justify-center border border-white/10 text-neutral-500 transition hover:border-white/25 hover:text-neutral-200'
                                }
                                aria-label={'Close diagnosis'}
                            >
                                <FontAwesomeIcon icon={faTimes} className={'text-[10px]'} />
                            </button>
                        </div>
                        {diagnosis.actions.length > 0 && (
                            <div className={'mb-2 flex flex-wrap gap-1.5'}>
                                {diagnosis.actions.map((action, index) => (
                                    <span
                                        key={`${action.tool}-${index}`}
                                        title={action.summary}
                                        className={
                                            'inline-flex max-w-full items-center gap-1.5 border px-1.5 py-0.5 font-mono text-[9px] ' +
                                            (action.ok
                                                ? 'border-venom-500/25 bg-venom-500/[0.08] text-venom-200'
                                                : 'border-red-500/25 bg-red-500/[0.08] text-red-300')
                                        }
                                    >
                                        <FontAwesomeIcon
                                            icon={action.ok ? faCheckCircle : faTimesCircle}
                                            className={'text-[9px]'}
                                        />
                                        <span className={'truncate'}>{action.tool}</span>
                                    </span>
                                ))}
                            </div>
                        )}
                        <div className={'max-h-72 overflow-y-auto pr-1'}>
                            {diagnosis.error ? (
                                <p className={'text-sm text-red-300'}>{diagnosis.message}</p>
                            ) : (
                                <Markdown content={diagnosis.message} />
                            )}
                        </div>
                    </div>
                )}
            </div>
        </div>
    );
};
