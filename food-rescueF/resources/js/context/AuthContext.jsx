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
    if (user?.role !== "restaurant") return;
    const interceptor = api.interceptors.response.use(undefined, (error) => {
      const token = localStorage.getItem("token");
      if (token && error.config?.headers?.Authorization === `Bearer ${token}` &&
          (error.response?.status === 401 || error.response?.data?.code === "DONOR_INACTIVE")) {
        clearSession();
      }
      return Promise.reject(error);
    });
    return () => api.interceptors.response.eject(interceptor);
  }, [user?.role]);

  const refresh = async () => {
    if (!localStorage.getItem("token")) {
      setUser(null);
      setLoading(false);
      return;
    }
    try {
      const { data } = await api.get("/auth/me");
      setUser(data);
    } catch {
      localStorage.removeItem("token");
      setUser(null);
    } finally {
      setLoading(false);
    }
  };

  useEffect(() => {
    refresh();
  }, []);

  const login = async (email, password) => {
    const { data } = await api.post("/auth/login", { email, password });
    localStorage.setItem("token", data.token);
    setUser(data.user);
    return data.user;
  };

  const register = async (payload) => {
    const { data } = await api.post("/auth/register", payload);
    if (data.registration) {
      clearSession();
      pendingApplication.current = {
        credentials: { email: payload.email, password: payload.password },
        data: { registration: data.registration, organization: null },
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
    <AuthContext.Provider value={{ user, loading, login, register, logout, refresh, updateProfile, pendingApplication, clearSession }}>
      {children}
    </AuthContext.Provider>
  );
}

export const useAuth = () => useContext(AuthContext);
