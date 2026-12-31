import React, { createContext, useContext, useEffect, useRef, useState } from "react";
import { api } from "../lib/api";

const AuthContext = createContext(null);

export function AuthProvider({ children }) {
  const [user, setUser] = useState(null);
  const [loading, setLoading] = useState(true);
  const pendingApplication = useRef(null);

  const clearSession = () => {
    localStorage.removeItem("token");
    setUser(null);
  };

  useEffect(() => {
    if (!user) return;
    const interceptor = api.interceptors.response.use(undefined, (error) => {
      const token = localStorage.getItem("token");
      const status = error.response?.status;
      const code = error.response?.data?.code;
      const publicRequest = ["/auth/login", "/donor/registration/access", "/donor/registration",
        "/beneficiary/registration/access", "/beneficiary/registration",
        "/volunteer/registration/access", "/volunteer/registration"].includes(error.config?.url);
      if (token && error.config?.headers?.Authorization === `Bearer ${token}` &&
          ((status === 401 && !publicRequest) || ["DONOR_INACTIVE", "BENEFICIARY_INACTIVE", "VOLUNTEER_INACTIVE", "ACCOUNT_INACTIVE"].includes(code))) {
        clearSession();
      }
      if (code === "TERMS_ACCEPTANCE_REQUIRED") checkSession();
      return Promise.reject(error);
    });
    const checkSession = () => {
      const token = localStorage.getItem("token");
      if (token) {
        api.get("/auth/me").then(({ data }) => {
          if (localStorage.getItem("token") === token) {
            setUser((current) => current?.current_terms_version !== data.current_terms_version ||
              current?.needs_terms_acceptance !== data.needs_terms_acceptance ||
              current?.has_outdated_terms !== data.has_outdated_terms ? data : current);
          }
        }).catch(() => {});
      }
    };
    window.addEventListener("focus", checkSession);
    return () => {
      api.interceptors.response.eject(interceptor);
      window.removeEventListener("focus", checkSession);
    };
  }, [user]);

  const refresh = async () => {
    const token = localStorage.getItem("token");
    if (!token) {
      setUser(null);
      setLoading(false);
      return;
    }
    try {
      const { data } = await api.get("/auth/me");
      if (token === localStorage.getItem("token")) setUser(data);
    } catch (error) {
      if (token !== localStorage.getItem("token")) return;
      if ([401, 403].includes(error.response?.status)) localStorage.removeItem("token");
      setUser(null);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    refresh();
    const syncAccount = (event) => {
      if (event.key === "token" || event.key === null) {
        // Discard private state and reconnect with the account selected in the other tab.
        window.location.reload();
      }
    };
    window.addEventListener("storage", syncAccount);
    return () => window.removeEventListener("storage", syncAccount);
  }, []);

  const login = async (identifier, password) => {
    const { data } = await api.post("/auth/login", { identifier, password });
    localStorage.setItem("token", data.token);
    setUser(data.user);
    return data.user;
  };

  const register = async (payload) => {
    const cleanPayload = {
      ...payload,
      email: payload.email?.trim() ? payload.email.trim() : null,
    };
    const { data } = await api.post("/auth/register", cleanPayload);
    if (data.registration) {
      clearSession();
      pendingApplication.current = {
        role: payload.role,
        credentials: {
          identifier: payload.phone || payload.email,
          email: payload.email || "",
          password: payload.password,
        },
        data: {
          registration: data.registration,
          organization: null,
          profile: ["beneficiary", "volunteer"].includes(payload.role)
            ? { full_name: payload.name, phone_number: payload.phone }
            : null,
        },
      };
      return null;
    }
    localStorage.setItem("token", data.token);
    setUser(data.user);
    return data.user;
  };

  const logout = async () => {
    try {
      await api.post("/auth/logout");
    } catch {}
    localStorage.removeItem("token");
    setUser(null);
  };

  const updateProfile = async (profile) => {
    const { data } = await api.patch("/auth/me", profile);
    setUser((current) => current?.id === data.id ? data : current);
    return data;
  };

  return (
    <AuthContext.Provider value={{ user, setUser, loading, login, register, logout, refresh, updateProfile, pendingApplication, clearSession }}>
      {children}
    </AuthContext.Provider>
  );
}

export const useAuth = () => useContext(AuthContext);
