// Intentamos determinar la base del sitio para que api.php se encuentre siempre en la raíz
const getApiUrl = () => {
  const isDev = window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';
  if (isDev) return 'api.php'; // En dev, Vite suele manejarlo relativo

  // En producción (Plesk), forzamos la raíz del dominio
  return '/api.php';
};

const API_URL = getApiUrl();

const isLocal = () =>
  window.location.hostname === 'localhost' || window.location.hostname === '127.0.0.1';

const LOG_OVERRIDES_KEY = 'mod_tracker_log_overrides';
const TOKEN_KEY = 'mod_tracker_token';
const SESSION_KEY = 'mod_tracker_session';
const MOCK_TOKEN = 'local-mock';

function getLogOverrides(): Record<string, { date: string; durationSeconds: number; comment?: string | null }> {
  try {
    const raw = localStorage.getItem(LOG_OVERRIDES_KEY);
    return raw ? JSON.parse(raw) : {};
  } catch {
    return {};
  }
}

function setLogOverride(logId: string, data: { date: string; durationSeconds: number; comment?: string | null }) {
  const overrides = getLogOverrides();
  overrides[logId] = data;
  localStorage.setItem(LOG_OVERRIDES_KEY, JSON.stringify(overrides));
}

/** Normaliza fecha a formato toDateString para consistencia con gráficas y listados */
function normalizeDateStr(dateStr: string): string {
  if (/^\d{4}-\d{2}-\d{2}$/.test(dateStr)) {
    return new Date(dateStr + 'T12:00:00').toDateString();
  }
  return dateStr;
}

// Usuarios locales para poder entrar sin BD (Admin y Grobas)
const LOCAL_MOCK_USERS = [
  { id: 'admin-001', username: 'Admin', password: '123456789', role: 'ADMIN', avatarSeed: 'admin-default', lastLogin: '', projectOrder: [] },
  { id: 'grobas-001', username: 'Grobas', password: '123456789', role: 'USER', avatarSeed: 'grobas-default', lastLogin: '', projectOrder: [] },
];

// Proyectos de prueba cuando no hay conexión a la BD (8 proyectos)
const LOCAL_MOCK_PROJECTS = [
  { id: 'PJ-DEMO-1', name: 'Phoenix Rebrand', category: 'Design Systems', color: 'vibrant-red' },
  { id: 'PJ-DEMO-2', name: 'Internal Audit', category: 'Finance & Legal', color: 'vibrant-blue' },
  { id: 'PJ-DEMO-3', name: 'Market Strategy', category: 'Q4 Social Strategy', color: 'vibrant-green' },
  { id: 'PJ-DEMO-4', name: 'API Layer', category: 'Stripe & PayPal Connect', color: 'vibrant-orange' },
  { id: 'PJ-DEMO-5', name: 'Mobile UI Kit', category: 'Product Design', color: 'vibrant-purple' },
  { id: 'PJ-DEMO-6', name: 'Style Guide', category: 'Business Strategy', color: 'vibrant-pink' },
  { id: 'PJ-DEMO-7', name: 'Client Portal', category: 'Support', color: 'vibrant-cyan' },
  { id: 'PJ-DEMO-8', name: 'Admin Core', category: 'Operations', color: 'vibrant-yellow' },
];

/** True when the error is the session-expired 401 already handled by the global hook. */
export const isUnauthenticated = (e: any): boolean => String(e?.message ?? '').startsWith('UNAUTHENTICATED');

export class DBService {
  private _dbConnected = false;
  private _onUnauthorized: (() => void) | null = null;

  setToken(token: string) { localStorage.setItem(TOKEN_KEY, token); }
  clearToken() { localStorage.removeItem(TOKEN_KEY); }
  hasToken(): boolean { return !!localStorage.getItem(TOKEN_KEY); }
  onUnauthorized(cb: (() => void) | null) { this._onUnauthorized = cb; }
  private isMock() { return isLocal() && !this._dbConnected; }

  private async request(action: string, method: string = 'GET', body?: any) {
    const baseUrl = API_URL.startsWith('/') ? API_URL : `/${API_URL}`;
    const fullUrl = action.includes('&')
      ? `${baseUrl}?${action}`
      : `${baseUrl}?action=${action}${method === 'DELETE' ? `&id=${body}` : ''}`;
    
    try {
      const headers: Record<string, string> = { 'Content-Type': 'application/json' };
      const token = localStorage.getItem(TOKEN_KEY);
      if (token) {
        // Both headers: some hosts (Plesk/FastCGI) strip Authorization
        headers['Authorization'] = `Bearer ${token}`;
        headers['X-Auth-Token'] = token;
      }
      const options: RequestInit = { method, headers };
      if (body && method !== 'GET' && method !== 'DELETE') options.body = JSON.stringify(body);

      const response = await fetch(fullUrl, options);
      
      if (response.status === 404) {
        throw new Error(`ERROR 404: El archivo no existe en: ${window.location.origin}${fullUrl}`);
      }

      const textData = await response.text();
      let data;
      try {
        data = JSON.parse(textData);
      } catch (parseError) {
        console.error("Respuesta no válida del servidor:", textData);
        throw new Error("El servidor no devolvió JSON.");
      }

      // Only UNAUTHENTICATED means the session is gone; INVALID_CREDENTIALS must not log the user out
      if (response.status === 401 && data.error === 'UNAUTHENTICATED') {
        this.clearToken();
        this._onUnauthorized?.();
      }
      if (data.error) throw new Error(`${data.error}: ${data.details || ''}`);
      return data;
    } catch (e: any) {
      console.error(`[DB ERROR] URL: ${fullUrl} | Mensaje: ${e.message}`);
      throw e;
    }
  }

  async checkConnection(): Promise<boolean> {
    try {
      const res = await this.request('status');
      this._dbConnected = res.status === 'online';
      return this._dbConnected;
    } catch (e) {
      this._dbConnected = false;
      return false;
    }
  }

  async init(): Promise<void> {
    await this.checkConnection();
  }

  // Maps a server user row (snake_case, never contains password) to the client shape
  private mapUser(u: any) {
    return {
      id: u.id,
      username: u.username,
      role: u.role,
      avatarSeed: u.avatar_seed,
      lastLogin: u.last_login,
      projectOrder: JSON.parse(u.project_order || '[]'),
      canModifyLogs: u.can_modify_logs === undefined || u.can_modify_logs === null ? true : parseInt(u.can_modify_logs) === 1
    };
  }

  private mockUsers() {
    return LOCAL_MOCK_USERS.map(({ password: _pw, ...u }) => ({ ...u, projectOrder: u.projectOrder ?? [], canModifyLogs: true }));
  }

  async login(username: string, password: string): Promise<any> {
    if (this.isMock()) {
      const m = LOCAL_MOCK_USERS.find(u => u.username.toLowerCase() === username.toLowerCase() && u.password === password);
      if (!m) throw new Error('INVALID_CREDENTIALS: Usuario o contraseña incorrectos.');
      this.setToken(MOCK_TOKEN);
      return this.mockUsers().find(u => u.id === m.id);
    }
    let res;
    try {
      res = await this.request('login', 'POST', { username, password });
    } catch (e: any) {
      // Expose the server error code (e.g. TOO_MANY_ATTEMPTS) so the UI can map it
      const code = String(e?.message ?? '').split(':')[0];
      if (code === 'TOO_MANY_ATTEMPTS') e.code = code;
      throw e;
    }
    this.setToken(res.token);
    return this.mapUser(res.user);
  }

  /** Validates the stored token and returns the fresh user (throws on 401 / network error). */
  async me(): Promise<any> {
    if (this.isMock()) {
      const cached = localStorage.getItem(SESSION_KEY);
      if (!cached) throw new Error('UNAUTHENTICATED: Sin sesión local.');
      return JSON.parse(cached);
    }
    const res = await this.request('me');
    return this.mapUser(res.user);
  }

  async logout(): Promise<void> {
    try {
      if (!this.isMock()) await this.request('logout', 'POST', {});
    } finally {
      this.clearToken();
    }
  }

  async getUsers(): Promise<any[]> {
    if (isLocal() && !this._dbConnected) return this.mockUsers();
    const data = await this.request('get_users');
    return data.map((u: any) => this.mapUser(u));
  }

  async saveUser(user: any, currentPassword?: string): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    return this.request('save_user', 'POST', currentPassword ? { ...user, currentPassword } : user);
  }

  async deleteUser(id: string): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    return this.request('delete_user', 'POST', { id });
  }

  async reorderProjects(orderedIds: string[]): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    return this.request('reorder_projects', 'POST', { orderedIds });
  }

  async getProjects(userId?: string): Promise<any[]> {
    if (isLocal() && !this._dbConnected) {
      return LOCAL_MOCK_PROJECTS.map(p => ({
        id: p.id,
        userId: userId ?? null,
        name: p.name,
        category: p.category,
        color: p.color,
        isGlobal: false,
        isHiddenForUser: false,
        creatorId: userId ?? null,
        status: 'Active' as const,
        runningSince: null,
        currentDaySeconds: 0,
        department: 'PRIVATE',
        isActive: true,
      }));
    }
    // Es vital pasar el userId para que el servidor nos dé el estado individualizado
    const action = userId ? `action=get_projects&userId=${encodeURIComponent(userId)}` : 'get_projects';
    const all = await this.request(action);
    // Fixed: Added userId mapping to satisfy Project interface requirements and support ownership-based logic in views
    return all.map((p: any) => ({
      id: p.id,
      userId: p.user_id || p.creator_id || null,
      name: p.name,
      category: p.category,
      color: p.color,
      isGlobal: parseInt(p.is_global) === 1,
      isHiddenForUser: parseInt(p.hidden_by_user || 0) === 1,
      creatorId: p.creator_id,
      status: p.running_since ? 'Running' : 'Active',
      runningSince: p.running_since,
      currentDaySeconds: parseInt(p.current_day_seconds || 0),
      sessionComment: p.session_comment ?? undefined,
      department: parseInt(p.is_global) === 1 ? 'GLOBAL' : 'PRIVATE',
      isActive: p.is_active === undefined ? true : parseInt(p.is_active) === 1
    }));
  }

  /**
   * mode 'timer' (default): only the caller's timer row; never sends name/scope/owner,
   *   so a timer save can never change project metadata or reassign an owner.
   * mode 'create': full payload for a new project (server forces personal for non-admins).
   * mode 'edit': metadata (id, name, category, color) plus `extra` (isGlobal, creatorId, isActive)
   *   only when the caller passes them explicitly.
   */
  async saveProject(
    project: any,
    mode: 'timer' | 'create' | 'edit' = 'timer',
    extra: { isGlobal?: boolean; creatorId?: string; isActive?: boolean } = {}
  ): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    let payload: any;
    if (mode === 'create') {
      payload = project;
    } else if (mode === 'edit') {
      payload = { id: project.id, name: project.name, category: project.category, color: project.color, ...extra };
    } else {
      payload = {
        id: project.id,
        userId: project.userId,
        runningSince: project.runningSince,
        currentDaySeconds: project.currentDaySeconds,
        sessionComment: project.sessionComment,
        isHiddenForUser: project.isHiddenForUser
      };
    }
    return this.request('save_project', 'POST', payload);
  }

  async deleteProject(id: string): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    return this.request('delete_project', 'DELETE', id);
  }

  async getLogs(userId?: string): Promise<any[]> {
    if (isLocal() && !this._dbConnected) {
      const { buildGrobasMockLogs, GROBAS_USER_ID } = await import('../mockData/grobasTestData');
      // Sin userId (historial) o para Grobas: devolver logs de prueba
      if (userId === undefined || userId === GROBAS_USER_ID) {
        let logs = buildGrobasMockLogs();
        const overrides = getLogOverrides();
        if (Object.keys(overrides).length > 0) {
          logs = logs.map((log) => {
            const o = overrides[log.id];
            if (!o) return log;
            return { ...log, date: o.date, durationSeconds: o.durationSeconds, comment: o.comment ?? undefined };
          });
          logs.sort((a, b) => new Date(b.date).getTime() - new Date(a.date).getTime());
        }
        return logs;
      }
      return [];
    }
    const action = userId ? `action=get_logs&userId=${encodeURIComponent(userId)}` : 'get_logs';
    const data = await this.request(action);
    return data.map((l: any) => ({
      id: l.id,
      userId: l.user_id,
      projectId: l.project_id,
      projectName: l.project_name,
      durationSeconds: parseInt(l.duration_seconds),
      date: normalizeDateStr(l.date_str ?? ''),
      status: l.status,
      comment: l.comment ?? undefined,
      created_at: l.created_at
    }));
  }

  async saveLog(log: any): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    return this.request('save_log', 'POST', log);
  }

  async deleteLog(id: string, modifiedByUserId?: string): Promise<void> {
    if (isLocal() && !this._dbConnected) return;
    const action = modifiedByUserId
      ? `action=delete_log&id=${encodeURIComponent(id)}&modifiedByUserId=${encodeURIComponent(modifiedByUserId)}`
      : `action=delete_log&id=${encodeURIComponent(id)}`;
    return this.request(action, 'DELETE');
  }

  async updateLog(payload: { id: string; durationSeconds: number; date: string; comment?: string | null; modifiedByUserId: string }): Promise<void> {
    if (isLocal() && !this._dbConnected) {
      const dateStr = normalizeDateStr(payload.date);
      setLogOverride(payload.id, { date: dateStr, durationSeconds: payload.durationSeconds, comment: payload.comment ?? null });
      return;
    }
    const dateStr = normalizeDateStr(payload.date);
    return this.request('update_log', 'POST', { ...payload, date: dateStr });
  }

  async getLogModificationHistory(logId: string): Promise<any[]> {
    if (isLocal() && !this._dbConnected) return [];
    const data = await this.request(`action=get_log_modification_history&logId=${encodeURIComponent(logId)}`);
    return Array.isArray(data) ? data : [];
  }
}

export const db = new DBService();
