import http from '@/api/http';

export interface VpsCapabilities {
    kvm: boolean;
    accel: string;
    mode: string;
    cpus: number;
    memory_mb: number;
    disk_free_gb: number;
    qemu: string;
}

export interface VpsPlan {
    key: string;
    label: string;
    node_id?: number | null;
    node?: string | null;
    memory_mb: number;
    vcpu: number;
    disk_gb: number;
    description: string;
    price_cents?: number | null;
    currency?: string;
    fits_node: boolean;
    fits_quota: boolean;
}

export interface VpsImage {
    key: string;
    label: string;
    os: 'linux' | 'windows';
    description: string;
    min_memory_mb: number;
    min_disk_gb: number;
    icon?: string | null;
    cached: boolean;
}

export interface VpsNode {
    id: number;
    name: string;
    fqdn: string;
    online: boolean;
    status: 'available' | 'out_of_stock' | 'offline';
    out_of_stock: boolean;
    memory_mb: number;
    disk_gb: number;
    free_memory_mb: number;
    free_disk_gb: number;
    location: { id: number | null; short: string; long: string };
}

export interface VpsQuota {
    max_instances: number;
    max_memory_mb: number;
    max_disk_gb: number;
    used_instances: number;
    used_memory_mb: number;
    used_disk_gb: number;
}

export interface VpsInstance {
    uuid: string;
    node_host?: string;
    name: string;
    hostname: string | null;
    ssh_username?: string;
    state: string;
    os: 'linux' | 'windows' | string;
    image: string;
    memory_mb: number | null;
    vcpu: number | null;
    disk_gb: number | null;
    ssh_port: number | null;
    rdp_port: number | null;
    serial_port?: number | null;
    vnc_port: number | null;
    vnc_password?: string | null;
    accel: string | null;
    serial_tail: string;
    error: string | null;
    uptime_seconds?: number | null;
    memory_rss_mb?: number | null;
    cpu_seconds?: number | null;
    autostart?: boolean;
    backup_count?: number;
    disk_bytes?: number | null;
    owner?: string | null;
    created_at?: string | number | null;
    background?: string | null;
    queue_position?: number | null;
    queue_total?: number | null;
}

export interface VpsStats {
    uuid: string;
    state: string;
    available: boolean;
    source: 'guest' | 'host' | string;
    reason?: string;
    cpu_percent: number | null;
    memory_used_bytes: number | null;
    memory_total_bytes: number | null;
    memory_free_bytes: number | null;
    disk_used_bytes: number | null;
    disk_total_bytes: number | null;
    disk_free_bytes: number | null;
    load_1: number | null;
    load_5: number | null;
    load_15: number | null;
    guest_uptime_seconds: number | null;
    network_rx_bytes: number | null;
    network_tx_bytes: number | null;
    network_rx_bps: number | null;
    network_tx_bps: number | null;
    sampled_at: number;
}

export interface VpsConsoleResult {
    command: string;
    output: string;
    exit_code: number | null;
    duration_ms: number;
}

export interface VpsConsoleSession {
    token: string;
    path?: string;
    mode: 'serial' | 'vnc';
    password: string;
    expires_in: number;
}

export interface VpsBackup {
    id: string;
    label?: string | null;
    created_at: number;
    size_bytes: number;
    disk_gb?: number | null;
    os?: string | null;
    state?: string | null;
}

export interface VpsFileEntry {
    name: string;
    path: string;
    type: 'dir' | 'file' | 'link';
    size: number;
    modified: number;
    mode?: number;
}

export interface VpsListing {
    path: string;
    entries: VpsFileEntry[];
    free_bytes: number | null;
}

export interface VpsCredentials {
    uuid: string;
    host?: string;
    username: string;
    password: string;
    vnc_password: string;
    vnc_port: number | null;
    ssh_port: number | null;
    rdp_port: number | null;
    os: string;
}

export interface VpsCatalogue {
    available: boolean;
    capabilities: VpsCapabilities;
    plans: VpsPlan[];
    images: VpsImage[];
    nodes: VpsNode[];
    quota: VpsQuota;
    permission: { allowed: boolean };
    windows_image_url: string;
    node_host: string;
    instances: VpsInstance[];
}

export interface VpsOperation {
    id: string;
    done: boolean;
    ok: boolean | null;
    state: string;
    message: string;
    result: Record<string, unknown>;
    error: string | null;
}

export interface DeployPayload {
    name: string;
    hostname?: string;
    node_id?: number;
    ssh_username?: string;
    plan: string;
    image: string;
    ssh_key?: string;
    password?: string;
}

export const getVpsCatalogue = async (scope?: 'own'): Promise<VpsCatalogue> => {
    const { data } = await http.get('/api/client/vps', { params: scope ? { scope } : undefined });

    return data;
};

export const deployVps = async (payload: DeployPayload): Promise<{ operation: string; uuid: string }> => {
    const { data } = await http.post('/api/client/vps', payload);

    return data;
};

export const vpsAction = async (
    uuid: string,
    action: string,
    payload: Record<string, unknown> = {}
): Promise<{ operation: string }> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/${action}`, payload);

    return data;
};

export const renameVps = async (uuid: string, name: string): Promise<{ name: string }> => {
    const { data } = await http.patch(`/api/client/vps/${uuid}`, { name });

    return data;
};

export const getVpsOperation = async (operation: string): Promise<VpsOperation> => {
    const { data } = await http.get(`/api/client/vps/operations/${operation}`);

    return data;
};

export const getVpsInstance = async (
    uuid: string
): Promise<{ instance: VpsInstance; node_host: string; images: VpsImage[] }> => {
    const { data } = await http.get(`/api/client/vps/${uuid}`);

    return data;
};

export const getVpsStats = async (uuid: string): Promise<VpsStats> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/stats`);

    return data;
};

export const runVpsConsole = async (uuid: string, command: string): Promise<VpsConsoleResult> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/console`, { command });

    return data;
};

export const createVpsConsoleSession = async (uuid: string): Promise<VpsConsoleSession> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/console-token`);

    return data;
};

export const getVpsCredentials = async (uuid: string): Promise<VpsCredentials> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/credentials`);

    return data;
};

export type VpsTunnelProvider = 'pinggy' | 'localhost.run';
export type VpsTunnelMode = 'tcp' | 'http';

export interface VpsTunnel {
    uuid: string;
    active: boolean;
    status: 'active' | 'expired' | 'stopped';
    url: string | null;
    host: string | null;
    port: number | null;
    ssh_port: number | null;
    rdp_port?: number | null;
    protocol?: 'ssh' | 'rdp';
    mode?: VpsTunnelMode;
    provider?: VpsTunnelProvider;
    guest_port?: number | null;
    target_port?: number | null;
    forward_port?: number | null;
    started_at: number | null;
    expires_at: number | null;
    remaining_seconds: number;
    log?: string;
}

export const vpsTunnel = async (
    uuid: string,
    action: 'start' | 'stop' | 'status',
    options?: { provider?: VpsTunnelProvider; mode?: VpsTunnelMode; guest_port?: number }
): Promise<VpsTunnel> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/tunnel/${action}`, options || {});

    return data;
};

export const updateVpsSettings = async (
    uuid: string,
    payload: { name?: string; autostart?: boolean; memory_mb?: number; vcpu?: number }
): Promise<{ instance: VpsInstance }> => {
    const { data } = await http.patch(`/api/client/vps/${uuid}`, payload);

    return data;
};

export const getVpsBackground = async (uuid: string): Promise<{ background: string | null; stored: string | null }> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/background`);

    return data;
};

export const updateVpsBackground = async (
    uuid: string,
    payload: { file?: File; url?: string }
): Promise<{ background: string | null }> => {
    const form = new FormData();
    if (payload.file) form.append('background', payload.file);
    if (payload.url) form.append('url', payload.url);

    const { data } = await http.post(`/api/client/vps/${uuid}/background`, form);

    return data;
};

export const clearVpsBackground = async (uuid: string): Promise<void> => {
    await http.delete(`/api/client/vps/${uuid}/background`);
};

export const getVpsBackups = async (uuid: string): Promise<{ backups: VpsBackup[] }> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/backups`);

    return data;
};

export const createVpsBackup = async (uuid: string, label: string): Promise<{ operation: string }> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/backups`, { label });

    return data;
};

export const restoreVpsBackup = async (uuid: string, backup: string): Promise<{ operation: string }> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/backups/${backup}/restore`);

    return data;
};

export const deleteVpsBackup = async (uuid: string, backup: string): Promise<{ deleted: boolean }> => {
    const { data } = await http.delete(`/api/client/vps/${uuid}/backups/${backup}`);

    return data;
};

export const getVpsFiles = async (uuid: string, path: string): Promise<VpsListing> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/files`, { params: { path } });

    return data;
};

export const uploadVpsFile = async (
    uuid: string,
    path: string,
    file: File,
    onProgress?: (percent: number) => void
): Promise<{ path: string }> => {
    const form = new FormData();
    form.append('path', path);
    form.append('file', file);

    const { data } = await http.post(`/api/client/vps/${uuid}/files`, form, {
        headers: { 'Content-Type': 'multipart/form-data' },
        onUploadProgress: (event) => {
            if (!onProgress) return;
            if (event.total) {
                onProgress(Math.min(100, Math.round((event.loaded / event.total) * 100)));
            } else {
                onProgress(-1);
            }
        },
    });

    return data;
};

export const mkdirVps = async (uuid: string, path: string, name: string): Promise<{ path: string }> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/files/mkdir`, { path, name });

    return data;
};

export const renameVpsFile = async (uuid: string, path: string, name: string): Promise<{ path: string }> => {
    const { data } = await http.post(`/api/client/vps/${uuid}/files/rename`, { path, name });

    return data;
};

export const deleteVpsFile = async (uuid: string, path: string): Promise<{ deleted: boolean }> => {
    const { data } = await http.delete(`/api/client/vps/${uuid}/files`, { data: { path } });

    return data;
};

export const downloadVpsFile = async (uuid: string, path: string): Promise<Blob> => {
    const { data } = await http.get(`/api/client/vps/${uuid}/files/download`, {
        params: { path },
        responseType: 'blob',
    });

    return data;
};
