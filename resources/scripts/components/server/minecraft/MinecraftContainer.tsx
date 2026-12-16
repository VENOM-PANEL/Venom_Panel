import React, { useEffect, useMemo, useState } from 'react';
import { FontAwesomeIcon } from '@fortawesome/react-fontawesome';
import {
    faBan,
    faCheck,
    faCircleNotch,
    faDownload,
    faPlug,
    faSearch,
    faShieldAlt,
    faSlidersH,
    faTrash,
    faUserShield,
    faUsers,
} from '@fortawesome/free-solid-svg-icons';
import ServerContentBlock from '@/components/elements/ServerContentBlock';
import Spinner from '@/components/elements/Spinner';
import Button from '@/components/elements/Button';
import Can from '@/components/elements/Can';
import { ServerContext } from '@/state/server';
import { useFlashKey } from '@/plugins/useFlash';
import {
    deleteMinecraftPlugin,
    getMinecraftOverview,
    installMinecraftPlugin,
    MinecraftOverview,
    MinecraftPlayer,
    MinecraftPlugin,
    MinecraftProperties,
    searchMinecraftPlugins,
    updateMinecraftPlayer,
    updateMinecraftProperties,
} from '@/api/server/minecraft';

type Tab = 'plugins' | 'players' | 'config';

const propertyFields: {
    key: string;
    label: string;
    type: 'text' | 'number' | 'select' | 'boolean';
    options?: string[];
    hint?: string;
}[] = [
    {
        key: 'motd',
        label: 'MOTD',
        type: 'text',
        hint: 'Message shown in the multiplayer server list. Use \\n for a second line.',
    },
    { key: 'server-name', label: 'Server name', type: 'text', hint: 'Friendly name used by some server software.' },
    { key: 'max-players', label: 'Max players', type: 'number' },
    { key: 'difficulty', label: 'Difficulty', type: 'select', options: ['peaceful', 'easy', 'normal', 'hard'] },
    {
        key: 'gamemode',
        label: 'Game mode',
        type: 'select',
        options: ['survival', 'creative', 'adventure', 'spectator'],
    },
    { key: 'pvp', label: 'PvP', type: 'boolean' },
    {
        key: 'online-mode',
        label: 'Online mode',
        type: 'boolean',
        hint: 'Requires Mojang authentication. Disable only for cracked/private servers.',
    },
    { key: 'white-list', label: 'Whitelist', type: 'boolean' },
    { key: 'enforce-whitelist', label: 'Enforce whitelist', type: 'boolean' },
    { key: 'view-distance', label: 'View distance', type: 'number' },
    { key: 'simulation-distance', label: 'Simulation distance', type: 'number' },
    { key: 'spawn-protection', label: 'Spawn protection', type: 'number' },
    { key: 'enable-command-block', label: 'Command blocks', type: 'boolean' },
    { key: 'allow-flight', label: 'Allow flight', type: 'boolean' },
    { key: 'allow-nether', label: 'Allow Nether', type: 'boolean' },
    { key: 'hardcore', label: 'Hardcore', type: 'boolean' },
    { key: 'player-idle-timeout', label: 'Idle timeout (min)', type: 'number' },
    { key: 'op-permission-level', label: 'OP permission level', type: 'number' },
    { key: 'function-permission-level', label: 'Function permission level', type: 'number' },
    { key: 'level-name', label: 'Level name', type: 'text' },
    { key: 'level-seed', label: 'Level seed', type: 'text' },
    { key: 'resource-pack', label: 'Resource pack URL', type: 'text' },
    { key: 'require-resource-pack', label: 'Require resource pack', type: 'boolean' },
];

const tone = (value: boolean, on = 'venom', off = 'neutral') => (value ? `text-${on}-300` : `text-${off}-500`);

const MinecraftContainer = () => {
    const uuid = ServerContext.useStoreState((state) => state.server.data!.uuid);
    const [overview, setOverview] = useState<MinecraftOverview | null>(null);
    const [tab, setTab] = useState<Tab>('plugins');
    const [query, setQuery] = useState('');
    const [results, setResults] = useState<MinecraftPlugin[]>([]);
    const [searching, setSearching] = useState(false);
    const [busy, setBusy] = useState<string | null>(null);
    const [playerName, setPlayerName] = useState('');
    const [playerAction, setPlayerAction] = useState('whitelist_add');
    const [properties, setProperties] = useState<MinecraftProperties>({});
    const { clearFlashes, clearAndAddHttpError } = useFlashKey('server:minecraft');

    const load = () =>
        getMinecraftOverview(uuid)
            .then((data) => {
                setOverview(data);
                setProperties(data.properties || {});
            })
            .catch((error) => clearAndAddHttpError(error));

    useEffect(() => {
        load();
    }, [uuid]);

    const doSearch = () => {
        if (!query.trim()) return;

        clearFlashes();
        setSearching(true);
        searchMinecraftPlugins(uuid, query)
            .then(setResults)
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setSearching(false));
    };

    const install = (plugin: MinecraftPlugin) => {
        clearFlashes();
        setBusy(plugin.id);
        installMinecraftPlugin(uuid, plugin)
            .then(() => load())
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const removePlugin = (filename: string) => {
        if (!window.confirm(`Remove ${filename}?`)) return;

        clearFlashes();
        setBusy(filename);
        deleteMinecraftPlugin(uuid, filename)
            .then(() => load())
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const playerActionFor = (player: MinecraftPlayer, action: string) => {
        clearFlashes();
        setBusy(player.uuid || player.name);

        const reason =
            action === 'ban'
                ? window.prompt('Ban reason', player.ban_reason || 'Banned by an operator.') || undefined
                : undefined;

        updateMinecraftPlayer(uuid, action, player.name, { uuid: player.uuid, reason })
            .then((players) => setOverview((current) => (current ? { ...current, players } : current)))
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const addPlayer = () => {
        if (!playerName.trim()) return;

        clearFlashes();
        setBusy('add-player');
        updateMinecraftPlayer(uuid, playerAction, playerName.trim())
            .then((players) => {
                setPlayerName('');
                setOverview((current) => (current ? { ...current, players } : current));
            })
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const saveProperties = () => {
        clearFlashes();
        setBusy('properties');
        updateMinecraftProperties(uuid, properties)
            .then((next) => {
                setProperties(next);
                setOverview((current) => (current ? { ...current, properties: next } : current));
            })
            .catch((error) => clearAndAddHttpError(error))
            .finally(() => setBusy(null));
    };

    const installed = overview?.installed_plugins || [];
    const players = overview?.players || [];
    const tabs = useMemo(
        () => [
            { id: 'plugins' as Tab, label: 'Plugins', icon: faPlug, count: installed.length },
            { id: 'players' as Tab, label: 'Players', icon: faUsers, count: players.length },
            { id: 'config' as Tab, label: 'Server config', icon: faSlidersH, count: null },
        ],
        [installed.length, players.length]
    );

    if (!overview) {
        return (
            <ServerContentBlock title={'Minecraft'} showFlashKey={'server:minecraft'}>
                <Spinner size={'large'} centered />
            </ServerContentBlock>
        );
    }

    if (!overview.is_minecraft) {
        return (
            <ServerContentBlock title={'Minecraft'} showFlashKey={'server:minecraft'}>
                <div className={'border border-amber-500/25 bg-amber-500/[0.05] p-5 text-sm text-amber-200/80'}>
                    This server is not using a Minecraft egg, so the Minecraft tools are unavailable. The plugin
                    installer and server.properties editor only work on Minecraft servers.
                </div>
            </ServerContentBlock>
        );
    }

    return (
        <ServerContentBlock
            title={'Minecraft'}
            description={`Plugins, players and server.properties for your ${overview.loader} server.`}
            showFlashKey={'server:minecraft'}
        >
            <div className={'mb-5 flex flex-wrap gap-1.5'}>
                {tabs.map((item) => (
                    <button
                        key={item.id}
                        type={'button'}
                        onClick={() => setTab(item.id)}
                        className={`flex items-center gap-2 border px-3 py-2 text-[10px] font-bold uppercase tracking-[0.14em] transition-colors ${
                            tab === item.id
                                ? 'border-venom-500/40 bg-venom-500/10 text-venom-300'
                                : 'border-white/[0.07] bg-white/[0.02] text-neutral-500 hover:text-neutral-200'
                        }`}
                    >
                        <FontAwesomeIcon icon={item.icon} className={'text-[10px]'} />
                        {item.label}
                        {item.count !== null && (
                            <span className={'font-mono text-[9px] text-neutral-600'}>{item.count}</span>
                        )}
                    </button>
                ))}
            </div>

            {tab === 'plugins' && (
                <div className={'grid gap-4 lg:grid-cols-[1fr_1fr]'}>
                    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                            Installed plugins
                        </p>
                        <div className={'mt-3 space-y-2'}>
                            {installed.length === 0 && (
                                <p className={'py-8 text-center text-xs text-neutral-600'}>No plugins installed yet.</p>
                            )}
                            {installed.map((plugin) => (
                                <div
                                    key={plugin.name}
                                    className={
                                        'flex items-center gap-3 border border-white/[0.06] bg-black/20 px-3 py-2'
                                    }
                                >
                                    <FontAwesomeIcon icon={faPlug} className={'text-[10px] text-venom-500'} />
                                    <div className={'min-w-0 flex-1'}>
                                        <p className={'truncate font-mono text-[11px] text-neutral-300'}>
                                            {plugin.name}
                                        </p>
                                        <p className={'text-[9px] text-neutral-600'}>
                                            {(plugin.size / 1024 / 1024).toFixed(2)} MB
                                        </p>
                                    </div>
                                    <Can action={'minecraft.plugins'}>
                                        <button
                                            type={'button'}
                                            onClick={() => removePlugin(plugin.name)}
                                            disabled={busy !== null}
                                            className={
                                                'text-red-400/70 transition-colors hover:text-red-300 disabled:opacity-40'
                                            }
                                            title={'Remove plugin'}
                                        >
                                            {busy === plugin.name ? (
                                                <FontAwesomeIcon icon={faCircleNotch} spin />
                                            ) : (
                                                <FontAwesomeIcon icon={faTrash} />
                                            )}
                                        </button>
                                    </Can>
                                </div>
                            ))}
                        </div>
                    </div>

                    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                            Install from Modrinth
                        </p>
                        <div className={'mt-3 flex gap-2'}>
                            <input
                                value={query}
                                onChange={(event) => setQuery(event.target.value)}
                                onKeyDown={(event) => event.key === 'Enter' && doSearch()}
                                className={
                                    'min-w-0 flex-1 border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                }
                                placeholder={'Search plugins, e.g. EssentialsX'}
                            />
                            <Button
                                color={'primary'}
                                size={'small'}
                                onClick={doSearch}
                                disabled={searching || !query.trim()}
                            >
                                {searching ? (
                                    <FontAwesomeIcon icon={faCircleNotch} spin />
                                ) : (
                                    <FontAwesomeIcon icon={faSearch} />
                                )}
                            </Button>
                        </div>
                        <div className={'mt-3 max-h-[420px] space-y-2 overflow-auto pr-1'}>
                            {results.length === 0 && !searching && (
                                <p className={'py-8 text-center text-xs text-neutral-600'}>
                                    Search Modrinth to install a plugin for {overview.loader}.
                                </p>
                            )}
                            {results.map((plugin) => (
                                <div key={plugin.id} className={'border border-white/[0.06] bg-black/20 p-3'}>
                                    <div className={'flex items-start gap-3'}>
                                        {plugin.icon_url ? (
                                            <img
                                                src={plugin.icon_url}
                                                alt={''}
                                                className={'h-9 w-9 flex-none object-cover'}
                                            />
                                        ) : (
                                            <div
                                                className={
                                                    'flex h-9 w-9 flex-none items-center justify-center bg-white/[0.04]'
                                                }
                                            >
                                                <FontAwesomeIcon icon={faPlug} className={'text-neutral-600'} />
                                            </div>
                                        )}
                                        <div className={'min-w-0 flex-1'}>
                                            <p className={'truncate text-xs font-semibold text-neutral-200'}>
                                                {plugin.title}
                                            </p>
                                            <p className={'line-clamp-2 text-[10px] leading-relaxed text-neutral-500'}>
                                                {plugin.description}
                                            </p>
                                            <p className={'mt-1 font-mono text-[9px] text-neutral-700'}>
                                                {plugin.author} · {plugin.downloads.toLocaleString()} downloads
                                            </p>
                                        </div>
                                        <Can action={'minecraft.plugins'}>
                                            <Button
                                                color={'grey'}
                                                size={'xsmall'}
                                                onClick={() => install(plugin)}
                                                disabled={busy !== null}
                                            >
                                                {busy === plugin.id ? (
                                                    <FontAwesomeIcon icon={faCircleNotch} spin />
                                                ) : (
                                                    <FontAwesomeIcon icon={faDownload} />
                                                )}
                                            </Button>
                                        </Can>
                                    </div>
                                </div>
                            ))}
                        </div>
                        <p className={'mt-3 text-[10px] leading-relaxed text-neutral-600'}>
                            Plugins are downloaded server-side by Wings. Restart the server after installing or removing
                            one.
                        </p>
                    </div>
                </div>
            )}

            {tab === 'players' && (
                <div className={'space-y-4'}>
                    <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                        <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                            Add or update a player
                        </p>
                        <div className={'mt-3 flex flex-col gap-2 sm:flex-row'}>
                            <input
                                value={playerName}
                                onChange={(event) => setPlayerName(event.target.value)}
                                className={
                                    'min-w-0 flex-1 border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                }
                                placeholder={'Minecraft username'}
                            />
                            <select
                                value={playerAction}
                                onChange={(event) => setPlayerAction(event.target.value)}
                                className={
                                    'border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                }
                            >
                                <option value={'whitelist_add'}>Whitelist</option>
                                <option value={'op_add'}>Make operator</option>
                                <option value={'ban'}>Ban</option>
                            </select>
                            <Can action={'minecraft.players'}>
                                <Button
                                    color={'primary'}
                                    size={'small'}
                                    onClick={addPlayer}
                                    disabled={busy !== null || !playerName.trim()}
                                >
                                    {busy === 'add-player' ? <FontAwesomeIcon icon={faCircleNotch} spin /> : 'Apply'}
                                </Button>
                            </Can>
                        </div>
                    </div>

                    <div className={'border border-white/[0.07] bg-[#08110c]'}>
                        <div className={'border-b border-white/[0.06] px-5 py-3'}>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                                Known players ({players.length})
                            </p>
                        </div>
                        <div className={'divide-y divide-white/[0.05]'}>
                            {players.length === 0 && (
                                <p className={'px-5 py-10 text-center text-xs text-neutral-600'}>
                                    No players found yet. Join the server once, or add a player above.
                                </p>
                            )}
                            {players.map((player) => (
                                <div
                                    key={player.uuid || player.name}
                                    className={'flex flex-wrap items-center gap-3 px-5 py-3'}
                                >
                                    <div className={'min-w-0 flex-1'}>
                                        <p className={'truncate text-xs font-semibold text-neutral-200'}>
                                            {player.name || 'Unknown'}
                                        </p>
                                        <p className={'truncate font-mono text-[9px] text-neutral-700'}>
                                            {player.uuid}
                                        </p>
                                    </div>
                                    <div
                                        className={
                                            'flex items-center gap-2 text-[9px] font-bold uppercase tracking-[0.12em]'
                                        }
                                    >
                                        <span className={tone(player.whitelisted)} title={'Whitelisted'}>
                                            <FontAwesomeIcon icon={faCheck} /> WL
                                        </span>
                                        <span className={tone(player.operator)} title={'Operator'}>
                                            <FontAwesomeIcon icon={faUserShield} /> OP
                                        </span>
                                        <span
                                            className={player.banned ? 'text-red-400' : 'text-neutral-600'}
                                            title={'Banned'}
                                        >
                                            <FontAwesomeIcon icon={faBan} /> Ban
                                        </span>
                                    </div>
                                    <Can action={'minecraft.players'}>
                                        <div className={'flex flex-wrap gap-1'}>
                                            <Button
                                                color={'grey'}
                                                size={'xsmall'}
                                                disabled={busy !== null}
                                                onClick={() =>
                                                    playerActionFor(
                                                        player,
                                                        player.whitelisted ? 'whitelist_remove' : 'whitelist_add'
                                                    )
                                                }
                                            >
                                                {player.whitelisted ? 'Unwhitelist' : 'Whitelist'}
                                            </Button>
                                            <Button
                                                color={'grey'}
                                                size={'xsmall'}
                                                disabled={busy !== null}
                                                onClick={() =>
                                                    playerActionFor(player, player.operator ? 'op_remove' : 'op_add')
                                                }
                                            >
                                                {player.operator ? 'Deop' : 'OP'}
                                            </Button>
                                            <Button
                                                color={'red'}
                                                isSecondary
                                                size={'xsmall'}
                                                disabled={busy !== null}
                                                onClick={() => playerActionFor(player, player.banned ? 'unban' : 'ban')}
                                            >
                                                {busy === (player.uuid || player.name) ? (
                                                    <FontAwesomeIcon icon={faCircleNotch} spin />
                                                ) : player.banned ? (
                                                    'Unban'
                                                ) : (
                                                    'Ban'
                                                )}
                                            </Button>
                                        </div>
                                    </Can>
                                </div>
                            ))}
                        </div>
                    </div>
                </div>
            )}

            {tab === 'config' && (
                <div className={'border border-white/[0.07] bg-[#08110c] p-5'}>
                    <div className={'flex flex-wrap items-center justify-between gap-3'}>
                        <div>
                            <p className={'text-[8px] font-bold uppercase tracking-[0.24em] text-neutral-600'}>
                                server.properties
                            </p>
                            <p className={'mt-1 text-xs text-neutral-500'}>
                                Changes are written directly to the server. Restart the server to apply them.
                            </p>
                        </div>
                        <Can action={'minecraft.config'}>
                            <Button color={'primary'} size={'small'} onClick={saveProperties} disabled={busy !== null}>
                                {busy === 'properties' ? <FontAwesomeIcon icon={faCircleNotch} spin /> : 'Save config'}
                            </Button>
                        </Can>
                    </div>

                    <div className={'mt-5 grid gap-4 md:grid-cols-2 xl:grid-cols-3'}>
                        {propertyFields.map((field) => {
                            const value = properties[field.key] ?? '';
                            const isBoolean = field.type === 'boolean';
                            const boolValue = ['true', '1', 'on', 'yes'].includes(String(value).toLowerCase());

                            return (
                                <div key={field.key}>
                                    <label
                                        className={
                                            'mb-1 block text-[9px] font-bold uppercase tracking-[0.18em] text-neutral-600'
                                        }
                                    >
                                        {field.label}
                                    </label>
                                    {field.type === 'select' ? (
                                        <select
                                            value={String(value)}
                                            onChange={(event) =>
                                                setProperties({ ...properties, [field.key]: event.target.value })
                                            }
                                            className={
                                                'w-full border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                            }
                                        >
                                            {!field.options?.includes(String(value)) && (
                                                <option value={String(value)}>{String(value) || '—'}</option>
                                            )}
                                            {field.options?.map((option) => (
                                                <option key={option} value={option}>
                                                    {option}
                                                </option>
                                            ))}
                                        </select>
                                    ) : isBoolean ? (
                                        <select
                                            value={boolValue ? 'true' : 'false'}
                                            onChange={(event) =>
                                                setProperties({ ...properties, [field.key]: event.target.value })
                                            }
                                            className={
                                                'w-full border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                            }
                                        >
                                            <option value={'true'}>true</option>
                                            <option value={'false'}>false</option>
                                        </select>
                                    ) : (
                                        <input
                                            type={field.type}
                                            value={String(value)}
                                            onChange={(event) =>
                                                setProperties({ ...properties, [field.key]: event.target.value })
                                            }
                                            className={
                                                'w-full border border-white/10 bg-black/30 px-3 py-2 text-xs text-neutral-200 outline-none focus:border-venom-500/50'
                                            }
                                        />
                                    )}
                                    {field.hint && (
                                        <p className={'mt-1 text-[9px] leading-relaxed text-neutral-700'}>
                                            {field.hint}
                                        </p>
                                    )}
                                </div>
                            );
                        })}
                    </div>

                    <div
                        className={
                            'mt-5 border border-white/[0.06] bg-black/20 p-3 text-[10px] leading-relaxed text-neutral-600'
                        }
                    >
                        <FontAwesomeIcon icon={faShieldAlt} className={'mr-2 text-venom-500/70'} />
                        Only known-safe server.properties keys are exposed here. The allocated port, RCON and other
                        infrastructure settings are managed by the panel.
                    </div>
                </div>
            )}
        </ServerContentBlock>
    );
};

export default MinecraftContainer;
