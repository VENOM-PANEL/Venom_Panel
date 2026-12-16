import http from '@/api/http';

export type TunnelProvider = 'sshx' | 'tmate';

export interface TunnelStatus {
    status: 'stopped' | 'starting' | 'running' | 'failed';
    message: string;
    url: string | null;
    ssh: string | null;
    updated: number | null;
}

export interface VpsStatus {
    is_vps: boolean;
    state: string;
    providers: Record<TunnelProvider, TunnelStatus>;
    logs: Record<TunnelProvider, string>;
}

export interface ExecResult {
    id: string;
    done: boolean;
    code: number | null;
    output: string;
    error: string;
}

export const getVpsStatus = async (uuid: string): Promise<VpsStatus> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/vps`);

    return data;
};

export const tunnelAction = async (
    uuid: string,
    provider: TunnelProvider,
    action: 'start' | 'stop'
): Promise<VpsStatus> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/vps/tunnel`, { provider, action });

    return data;
};

export const runVpsCommand = async (uuid: string, command: string): Promise<string> => {
    const { data } = await http.post(`/api/client/servers/${uuid}/vps/exec`, { command });

    return data.id;
};

export const getVpsCommand = async (uuid: string, id: string): Promise<ExecResult> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/vps/exec/${id}`);

    return data;
};
