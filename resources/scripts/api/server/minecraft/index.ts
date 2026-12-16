import http from '@/api/http';

export interface MinecraftPlugin {
    id: string;
    slug: string;
    title: string;
    description: string;
    author: string;
    downloads: number;
    icon_url: string | null;
    categories: string[];
}

export interface InstalledPlugin {
    name: string;
    size: number;
    modified: string | null;
}

export interface MinecraftPlayer {
    uuid: string;
    name: string;
    whitelisted: boolean;
    operator: boolean;
    banned: boolean;
    ban_reason: string | null;
    last_seen: string | null;
}

export type MinecraftProperties = Record<string, string | null>;

export interface MinecraftOverview {
    is_minecraft: boolean;
    loader: string;
    installed_plugins: InstalledPlugin[];
    players: MinecraftPlayer[];
    properties: MinecraftProperties;
}

export const getMinecraftOverview = async (uuid: string): Promise<MinecraftOverview> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/minecraft`);

    return data;
};

export const searchMinecraftPlugins = async (uuid: string, query: string): Promise<MinecraftPlugin[]> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/minecraft/plugins`, { params: { query } });

    return data.data || [];
};

export const installMinecraftPlugin = async (uuid: string, plugin: MinecraftPlugin): Promise<{ message: string }> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/minecraft/plugins`, {
        project_id: plugin.id,
        project_slug: plugin.slug,
    });

    return data;
};

export const deleteMinecraftPlugin = async (uuid: string, filename: string): Promise<{ message: string }> => {
    const { data } = await http.delete(`/api/client/servers/${uuid}/minecraft/plugins`, { data: { filename } });

    return data;
};

export const getMinecraftPlayers = async (uuid: string): Promise<MinecraftPlayer[]> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/minecraft/players`);

    return data.data || [];
};

export const updateMinecraftPlayer = async (
    uuid: string,
    action: string,
    name: string,
    extra: { uuid?: string; reason?: string } = {}
): Promise<MinecraftPlayer[]> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/minecraft/players`, { action, name, ...extra });

    return data.data || [];
};

export const getMinecraftProperties = async (uuid: string): Promise<MinecraftProperties> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/minecraft/properties`);

    return data.data || {};
};

export const updateMinecraftProperties = async (
    uuid: string,
    properties: MinecraftProperties
): Promise<MinecraftProperties> => {
    const { data } = await http.put(`/api/client/servers/${uuid}/minecraft/properties`, { properties });

    return data.data || {};
};
