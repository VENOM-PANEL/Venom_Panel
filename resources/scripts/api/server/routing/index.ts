import http from '@/api/http';

export type RoutingProviderId = 'pinggy' | 'bore' | 'minekube';

export interface RoutingProvider {
    id: RoutingProviderId;
    name: string;
    description: string;
    available: boolean;
    requires_running: boolean;
}

export interface RoutingStatus {
    provider: RoutingProviderId | null;
    status: 'stopped' | 'starting' | 'running' | 'installed' | 'failed';
    address: string | null;
    logs: string;
    providers: RoutingProvider[];
    target: {
        host: string | null;
        port: number | null;
        allocation: string | null;
    };
    restart_required?: boolean;
}

export const getRouting = async (uuid: string): Promise<RoutingStatus> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/routing`);

    return data;
};

export const startRouting = async (uuid: string, provider: RoutingProviderId): Promise<RoutingStatus> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/routing/start`, { provider });

    return data;
};

export const stopRouting = async (uuid: string): Promise<RoutingStatus> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/routing/stop`);

    return data;
};

export const getRoutingLogs = async (uuid: string): Promise<string> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/routing/logs`);

    return data.logs || '';
};
