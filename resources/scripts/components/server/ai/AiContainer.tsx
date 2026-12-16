import React, { useEffect, useMemo, useRef, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faCheckCircle,
    faExclamationCircle,
    faLightbulb,
    faPaperPlane,
    faRobot,
    faShieldAlt,
    faSpinner,
    faTimesCircle,
    faTrashAlt,
} from '@fortawesome/free-solid-svg-icons';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import Markdown from '@/components/server/ai/Markdown';
import { ServerContext } from '@/state/server';
import { httpErrorToHuman } from '@/api/http';
import { AiAction, AiMessage, AiStatus, clearAiHistory, getAiHistory, getAiStatus, sendAiChat } from '@/api/server/ai';

interface ChatEntry {
    id: string;
    role: 'user' | 'assistant' | 'error';
    content: string;
    actions?: AiAction[];
    model?: string;
}

const QUICK_PROMPTS = [
    'Show this server’s info and live resource usage.',
    'List the files in the server root and explain the layout.',
    'Read server.properties and suggest safe improvements.',
    'Check for common configuration mistakes and fix them.',
];

const ActionBadge = ({ action }: { action: AiAction }) => (
    <span
        className={
            'inline-flex max-w-full items-center gap-1.5 border px-2 py-1 font-mono text-[10px] font-medium ' +
            (action.ok
                ? 'border-venom-500/25 bg-venom-500/[0.08] text-venom-200'
                : 'border-red-500/25 bg-red-500/[0.08] text-red-300')
        }
        title={action.summary}
    >
        <FontAwesomeIcon icon={action.ok ? faCheckCircle : faTimesCircle} className={'text-[10px]'} />
        <span className={'truncate'}>{action.tool}</span>
    </span>
);

const Bubble = ({ entry }: { entry: ChatEntry }) => {
    if (entry.role === 'user') {
        return (
            <div className={'flex justify-end'}>
                <div
                    className={
                        'max-w-[85%] whitespace-pre-wrap break-words border border-venom-500/25 bg-venom-500/[0.09] px-3.5 py-2.5 text-sm text-neutral-100'
                    }
                >
                    {entry.content}
                </div>
            </div>
        );
    }

    if (entry.role === 'error') {
        return (
            <div className={'flex justify-start'}>
                <div
                    className={
                        'max-w-[85%] whitespace-pre-wrap break-words border border-red-500/25 bg-red-500/[0.08] px-3.5 py-2.5 text-sm text-red-200'
                    }
                >
                    {entry.content}
                </div>
            </div>
        );
    }

    return (
        <div className={'flex items-start gap-2.5'}>
            <span
                className={
                    'mt-0.5 flex h-7 w-7 flex-shrink-0 items-center justify-center border border-venom-500/25 bg-venom-500/[0.08] text-venom-300'
                }
            >
                <FontAwesomeIcon icon={faRobot} className={'h-3.5 w-3.5'} />
            </span>
            <div className={'min-w-0 flex-1'}>
                <div className={'max-w-full break-words border border-white/[0.06] bg-black/30 px-3.5 py-2.5'}>
                    <Markdown content={entry.content} />
                </div>
                {!!entry.actions?.length && (
                    <div className={'mt-2 flex flex-wrap gap-1.5'}>
                        {entry.actions.map((action, index) => (
                            <ActionBadge key={`${entry.id}-${index}-${action.tool}`} action={action} />
                        ))}
                    </div>
                )}
                {entry.model && (
                    <p className={'mt-1.5 text-[10px] uppercase tracking-wider text-neutral-600'}>{entry.model}</p>
                )}
            </div>
        </div>
    );
};

const CapabilityRow = ({ label, enabled }: { label: string; enabled: boolean }) => (
    <div className={'flex items-center justify-between gap-2 text-xs'}>
        <span className={'text-neutral-400'}>{label}</span>
        <span
            className={
                'inline-flex items-center gap-1 px-1.5 py-0.5 text-[9px] font-bold uppercase tracking-[0.14em] ' +
                (enabled ? 'bg-venom-500/[0.08] text-venom-300' : 'bg-white/[0.04] text-neutral-600')
            }
        >
            <FontAwesomeIcon icon={enabled ? faCheckCircle : faTimesCircle} className={'text-[9px]'} />
            {enabled ? 'On' : 'Off'}
        </span>
    </div>
);

export default () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const [status, setStatus] = useState<AiStatus | null>(null);
    const [statusError, setStatusError] = useState<string | null>(null);
    const [entries, setEntries] = useState<ChatEntry[]>([]);
    const [input, setInput] = useState('');
    const [pending, setPending] = useState(false);
    const [clearing, setClearing] = useState(false);
    const [selectedModel, setSelectedModel] = useState('');
    const [historyLoaded, setHistoryLoaded] = useState(false);
    const nextId = useRef(1);
    const bottomRef = useRef<HTMLDivElement | null>(null);
    const textareaRef = useRef<HTMLTextAreaElement | null>(null);

    const modelStorageKey = `venom.ai.model.${uuid}`;

    const loadConversation = () => {
        setStatusError(null);
        setHistoryLoaded(false);

        Promise.all([getAiStatus(uuid), getAiHistory(uuid)])
            .then(([nextStatus, history]) => {
                setStatus(nextStatus);

                const saved: ChatEntry[] = history.map((message) => ({
                    id: `message-${message.id}`,
                    role: message.role,
                    content: message.content,
                    actions: message.actions || [],
                    model: message.model || undefined,
                }));

                setEntries(saved);
                nextId.current = saved.length + 1;

                let stored: string | null = null;
                try {
                    stored = window.localStorage.getItem(modelStorageKey);
                } catch {
                    stored = null;
                }

                const models = nextStatus.models?.length ? nextStatus.models : [nextStatus.model];
                setSelectedModel(stored && models.includes(stored) ? stored : nextStatus.model || models[0] || '');
                setHistoryLoaded(true);
            })
            .catch((error) => setStatusError(httpErrorToHuman(error)));
    };

    useEffect(loadConversation, [uuid]);

    useEffect(() => {
        bottomRef.current?.scrollIntoView({ behavior: 'smooth', block: 'end' });
    }, [entries, pending]);

    useEffect(() => {
        if (!selectedModel) {
            return;
        }

        try {
            window.localStorage.setItem(modelStorageKey, selectedModel);
        } catch {
            // Private mode or storage disabled; the in-memory selection still works.
        }
    }, [modelStorageKey, selectedModel]);

    const apiMessages = useMemo<AiMessage[]>(
        () =>
            entries
                .filter((entry) => entry.role === 'user' || entry.role === 'assistant')
                .map((entry) => ({ role: entry.role as AiMessage['role'], content: entry.content })),
        [entries]
    );

    const usable = status?.enabled && status.configured;
    const availableModels = status?.models?.length ? status.models : status?.model ? [status.model] : [];

    const submit = (raw?: string) => {
        const content = (raw ?? input).trim();
        if (!content || pending || !status) {
            return;
        }

        const maxLength = status.max_message_length || 20000;
        if (content.length > maxLength) {
            setEntries((current) => [
                ...current,
                {
                    id: `local-${nextId.current++}`,
                    role: 'error',
                    content: `Message is too long (${content.length} characters). The limit is ${maxLength}.`,
                },
            ]);

            return;
        }

        const history = [...apiMessages, { role: 'user' as const, content }].slice(-(status.max_messages || 80));

        setEntries((current) => [...current, { id: `local-${nextId.current++}`, role: 'user', content }]);
        setInput('');
        setPending(true);

        sendAiChat(uuid, history, selectedModel || status.model)
            .then((response) => {
                setEntries((current) => [
                    ...current,
                    {
                        id: `local-${nextId.current++}`,
                        role: 'assistant',
                        content: response.message || 'The assistant returned an empty response.',
                        actions: response.actions,
                        model: response.model,
                    },
                ]);
            })
            .catch((error) => {
                setEntries((current) => [
                    ...current,
                    { id: `local-${nextId.current++}`, role: 'error', content: httpErrorToHuman(error) },
                ]);
            })
            .then(() => setPending(false));
    };

    const onKeyDown = (event: React.KeyboardEvent<HTMLTextAreaElement>) => {
        if (event.key === 'Enter' && !event.shiftKey) {
            event.preventDefault();
            submit();
        }
    };

    const retry = () => {
        loadConversation();
    };

    const clearChat = () => {
        if (pending || clearing) {
            return;
        }

        setClearing(true);
        clearAiHistory(uuid)
            .then(() => {
                setEntries([]);
                nextId.current = 1;
            })
            .catch((error) => {
                setEntries((current) => [
                    ...current,
                    { id: `local-${nextId.current++}`, role: 'error', content: httpErrorToHuman(error) },
                ]);
            })
            .then(() => setClearing(false));
    };

    if (statusError) {
        return (
            <ServerContentBlock title={'AI Assistant'}>
                <div
                    className={
                        'flex flex-col items-center gap-3 border border-red-500/25 bg-red-500/[0.05] px-6 py-12 text-center'
                    }
                >
                    <FontAwesomeIcon icon={faExclamationCircle} className={'h-7 w-7 text-red-400'} />
                    <div>
                        <h3 className={'font-header text-lg font-semibold text-neutral-100'}>
                            Could not load the AI assistant
                        </h3>
                        <p className={'mt-1 max-w-lg text-sm text-neutral-400'}>{statusError}</p>
                    </div>
                    <button
                        type={'button'}
                        onClick={retry}
                        className={
                            'border border-venom-500/30 bg-venom-500 px-4 py-2 text-[10px] font-bold uppercase tracking-[0.14em] text-black transition-colors hover:bg-venom-400'
                        }
                    >
                        Try again
                    </button>
                </div>
            </ServerContentBlock>
        );
    }

    if (!status || !historyLoaded) {
        return (
            <ServerContentBlock title={'AI Assistant'}>
                <Spinner centered />
            </ServerContentBlock>
        );
    }

    if (!usable) {
        return (
            <ServerContentBlock
                title={'AI Assistant'}
                description={'An AI agent that can inspect and manage this server for you.'}
            >
                <div
                    className={
                        'flex flex-col items-center gap-4 border border-amber-500/20 bg-amber-500/[0.04] px-6 py-14 text-center'
                    }
                >
                    <span
                        className={
                            'flex h-14 w-14 items-center justify-center border border-amber-500/25 bg-amber-500/[0.08] text-amber-300'
                        }
                    >
                        <FontAwesomeIcon icon={faRobot} className={'h-6 w-6'} />
                    </span>
                    <div>
                        <h3 className={'font-header text-lg font-semibold text-neutral-100'}>
                            {status.enabled ? 'The AI assistant is not configured yet' : 'The AI assistant is disabled'}
                        </h3>
                        <p className={'mt-1 max-w-lg text-sm text-neutral-400'}>
                            {status.enabled
                                ? 'An administrator needs to pick a provider, model and API key in Admin → Settings → AI Assistant before it can be used.'
                                : 'An administrator can enable the AI assistant in Admin → Settings → AI Assistant.'}
                        </p>
                    </div>
                    {status.enabled && (
                        <p className={'text-xs text-neutral-600'}>
                            Once configured, this page lets the assistant read and edit files, run console commands,
                            change power state and manage backups — limited by your server permissions.
                        </p>
                    )}
                </div>
            </ServerContentBlock>
        );
    }

    return (
        <ServerContentBlock
            title={'AI Assistant'}
            description={
                'Ask the AI to inspect, fix or manage this server. Every action is checked against your permissions.'
            }
            headerActions={
                <button
                    type={'button'}
                    onClick={clearChat}
                    disabled={pending || clearing || !entries.length}
                    className={
                        'inline-flex items-center gap-2 border border-white/10 bg-transparent px-3 py-2 text-[9px] font-bold uppercase tracking-[0.16em] text-neutral-400 transition-colors hover:border-red-500/30 hover:text-red-300 disabled:cursor-not-allowed disabled:opacity-40'
                    }
                >
                    <FontAwesomeIcon
                        icon={clearing ? faSpinner : faTrashAlt}
                        spin={clearing}
                        className={'text-[11px]'}
                    />
                    {clearing ? 'Clearing…' : 'Clear chat'}
                </button>
            }
        >
            <div className={'grid gap-4 lg:grid-cols-[minmax(0,1fr)_280px]'}>
                <div className={'venom-panel venom-clip flex min-h-[60vh] min-w-0 flex-col overflow-hidden'}>
                    <div
                        className={
                            'flex flex-wrap items-center justify-between gap-2 border-b border-white/[0.07] bg-black/30 px-4 py-2.5'
                        }
                    >
                        <div className={'flex min-w-0 items-center gap-2 text-xs text-neutral-400'}>
                            <span
                                className={
                                    'flex h-5 items-center border border-venom-500/30 bg-venom-500/10 px-1.5 font-mono text-[8px] font-bold uppercase tracking-[0.16em] text-venom-300'
                                }
                            >
                                AI-01
                            </span>
                            <span className={'truncate'}>
                                {status.provider_label} ·{' '}
                                <span className={'font-mono'}>{selectedModel || status.model}</span>
                            </span>
                        </div>
                        <div className={'flex min-w-0 items-center gap-2'}>
                            <span className={'font-mono text-[8px] uppercase tracking-[0.18em] text-neutral-600'}>
                                Model
                            </span>
                            <select
                                value={selectedModel || status.model}
                                onChange={(event) => setSelectedModel(event.target.value)}
                                disabled={pending || availableModels.length < 2}
                                title={'Choose the AI model used for new messages'}
                                className={
                                    'max-w-[220px] truncate border border-white/10 bg-black/50 px-2 py-1 font-mono text-[10px] text-venom-200 focus:border-venom-500/50 focus:outline-none disabled:opacity-60'
                                }
                            >
                                {availableModels.map((model) => (
                                    <option key={model} value={model}>
                                        {model}
                                    </option>
                                ))}
                            </select>
                            <span
                                className={
                                    'hidden font-mono text-[8px] uppercase tracking-[0.2em] text-neutral-700 sm:inline'
                                }
                            >
                                saved
                            </span>
                        </div>
                    </div>

                    <div className={'min-h-0 flex-1 space-y-4 overflow-y-auto px-4 py-4'}>
                        {!entries.length && (
                            <div className={'flex flex-col items-center gap-4 py-8 text-center'}>
                                <span
                                    className={
                                        'flex h-14 w-14 items-center justify-center border border-venom-500/25 bg-venom-500/[0.06] text-venom-300'
                                    }
                                    style={{
                                        clipPath: 'polygon(0 0, calc(100% - 10px) 0, 100% 10px, 100% 100%, 0 100%)',
                                    }}
                                >
                                    <FontAwesomeIcon icon={faRobot} className={'h-6 w-6'} />
                                </span>
                                <div>
                                    <h3 className={'font-header text-lg font-semibold text-neutral-100'}>
                                        How can I help with this server?
                                    </h3>
                                    <p className={'mt-1 max-w-md text-sm text-neutral-500'}>
                                        I can read and edit files, fix configuration bugs, run console commands, check
                                        resources and manage backups.
                                    </p>
                                </div>
                                <div className={'flex w-full max-w-lg flex-wrap justify-center gap-2'}>
                                    {QUICK_PROMPTS.map((prompt) => (
                                        <button
                                            key={prompt}
                                            type={'button'}
                                            onClick={() => submit(prompt)}
                                            disabled={pending}
                                            className={
                                                'border border-white/[0.08] bg-black/30 px-3 py-1.5 text-[11px] text-neutral-400 transition-colors hover:border-venom-500/40 hover:text-venom-200 disabled:opacity-40'
                                            }
                                        >
                                            {prompt}
                                        </button>
                                    ))}
                                </div>
                            </div>
                        )}

                        {entries.map((entry) => (
                            <Bubble key={entry.id} entry={entry} />
                        ))}

                        {pending && (
                            <div className={'flex items-center gap-2.5 text-xs text-neutral-500'}>
                                <span
                                    className={
                                        'flex h-7 w-7 items-center justify-center border border-venom-500/25 bg-venom-500/[0.08] text-venom-300'
                                    }
                                >
                                    <FontAwesomeIcon icon={faSpinner} spin className={'h-3.5 w-3.5'} />
                                </span>
                                Working on it — this can take a few seconds…
                            </div>
                        )}

                        <div ref={bottomRef} />
                    </div>

                    <div className={'border-t border-white/[0.07] bg-black/20 p-3'}>
                        <div className={'flex items-end gap-2'}>
                            <textarea
                                ref={textareaRef}
                                value={input}
                                onChange={(event) => setInput(event.target.value)}
                                onKeyDown={onKeyDown}
                                rows={1}
                                maxLength={status.max_message_length || 20000}
                                placeholder={'Ask the AI to do something… (Enter to send, Shift+Enter for a new line)'}
                                disabled={pending}
                                className={
                                    'max-h-40 min-h-[44px] w-full resize-y border border-white/10 bg-black/40 px-3 py-2.5 font-mono text-sm text-neutral-100 placeholder:text-neutral-700 focus:border-venom-500/50 focus:outline-none disabled:opacity-60'
                                }
                            />
                            <button
                                type={'button'}
                                onClick={() => submit()}
                                disabled={pending || !input.trim()}
                                className={
                                    'inline-flex h-11 w-11 flex-shrink-0 items-center justify-center bg-venom-500 text-black transition-colors hover:bg-venom-400 disabled:cursor-not-allowed disabled:bg-white/[0.06] disabled:text-neutral-600'
                                }
                                style={{ clipPath: 'polygon(0 0, 100% 0, 100% 72%, 72% 100%, 0 100%)' }}
                                title={'Send'}
                            >
                                <FontAwesomeIcon icon={pending ? faSpinner : faPaperPlane} spin={pending} />
                            </button>
                        </div>
                        <p className={'mt-2 font-mono text-[9px] uppercase tracking-[0.1em] text-neutral-700'}>
                            AI can make mistakes · review before restarting · actions are permission-gated
                        </p>
                    </div>
                </div>

                <aside className={'space-y-3'}>
                    <div className={'venom-panel p-4'}>
                        <h3
                            className={
                                'mb-3 flex items-center gap-2 text-[9px] font-bold uppercase tracking-[0.22em] text-neutral-500'
                            }
                        >
                            <FontAwesomeIcon icon={faShieldAlt} className={'text-venom-400'} />
                            Allowed actions
                        </h3>
                        <div className={'space-y-2'}>
                            <CapabilityRow label={'Read files'} enabled />
                            <CapabilityRow label={'Write files'} enabled={status.features.file_write} />
                            <CapabilityRow label={'Delete files'} enabled={status.features.delete} />
                            <CapabilityRow label={'Console commands'} enabled={status.features.command} />
                            <CapabilityRow label={'Power actions'} enabled={status.features.power} />
                            <CapabilityRow label={'Backups'} enabled={status.features.backups} />
                        </div>
                        <p
                            className={
                                'mt-3 border-t border-white/[0.06] pt-3 text-[10px] leading-relaxed text-neutral-600'
                            }
                        >
                            Every action is also checked against your own server permissions.
                        </p>
                    </div>

                    <div className={'venom-panel p-4'}>
                        <h3
                            className={
                                'mb-2 flex items-center gap-2 text-[9px] font-bold uppercase tracking-[0.22em] text-neutral-500'
                            }
                        >
                            <FontAwesomeIcon icon={faLightbulb} className={'text-amber-300'} />
                            Operator tips
                        </h3>
                        <ul className={'space-y-1.5 text-[10px] leading-relaxed text-neutral-600'}>
                            <li>Conversations are saved automatically and survive a page reload.</li>
                            <li>Be specific: “read /plugins/config.yml and fix the duplicate key”.</li>
                            <li>Ask for a plugin by name, e.g. “install LuckPerms from Modrinth”.</li>
                            <li>Ask it to show the file after editing so you can verify.</li>
                            <li>Changes to configs usually need a server restart.</li>
                        </ul>
                    </div>
                </aside>
            </div>
        </ServerContentBlock>
    );
};
