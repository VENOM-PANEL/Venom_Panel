import http from '@/api/http';

export type AiRole = 'user' | 'assistant';

export interface AiMessage {
    role: AiRole;
    content: string;
}

export interface AiAction {
    tool: string;
    ok: boolean;
    summary: string;
}

export interface AiStatus {
    enabled: boolean;
    configured: boolean;
    provider: string;
    provider_label: string;
    model: string;
    models: string[];
    history_limit: number;
    features: {
        files: boolean;
        file_write: boolean;
        command: boolean;
        power: boolean;
        delete: boolean;
        backups: boolean;
    };
    max_messages: number;
    max_message_length: number;
}

export interface AiHistoryMessage {
    id: number;
    role: AiRole;
    content: string;
    actions: AiAction[];
    model: string | null;
    created_at: string | null;
}

export interface AiChatResponse {
    message: string;
    actions: AiAction[];
    model: string;
    rounds: number;
    usage?: {
        prompt_tokens?: number;
        completion_tokens?: number;
        total_tokens?: number;
    } | null;
}

export const getAiStatus = async (uuid: string): Promise<AiStatus> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/ai/status`);

    return data as AiStatus;
};

export const getAiHistory = async (uuid: string): Promise<AiHistoryMessage[]> => {
    const { data } = await http.get(`/api/client/servers/${uuid}/ai/history`);

    return (data?.messages || []) as AiHistoryMessage[];
};

export const clearAiHistory = async (uuid: string): Promise<void> => {
    await http.delete(`/api/client/servers/${uuid}/ai/history`);
};

export const sendAiChat = async (uuid: string, messages: AiMessage[], model?: string): Promise<AiChatResponse> => {
    const { data } = await http.post(
        `/api/client/servers/${uuid}/ai/chat`,
        { messages, ...(model ? { model } : {}) },
        { timeout: 180000 }
    );

    return data as AiChatResponse;
};

export interface AiDiagnoseResponse extends AiChatResponse {
    diagnosis: boolean;
}

export const diagnoseServer = async (
    uuid: string,
    consoleText: string,
    focus?: string
): Promise<AiDiagnoseResponse> => {
    const { data } = await http.post(
        `/api/client/servers/${uuid}/ai/diagnose`,
        { console: consoleText, ...(focus ? { focus } : {}) },
        { timeout: 300000 }
    );

    return data as AiDiagnoseResponse;
};
