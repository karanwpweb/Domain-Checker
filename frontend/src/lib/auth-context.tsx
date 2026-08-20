"use client";

import { createContext, useCallback, useContext, useEffect, useState } from "react";
import { useRouter } from "next/navigation";
import { api, clearToken, getToken, setToken } from "./api";
import type { User } from "./types";

interface AuthState {
  user: User | null;
  loading: boolean;
  login: (email: string, password: string) => Promise<void>;
  logout: () => Promise<void>;
  can: (action: "submit" | "review" | "settings") => boolean;
}

const AuthContext = createContext<AuthState | null>(null);

export function AuthProvider({ children }: { children: React.ReactNode }) {
  const [user, setUser] = useState<User | null>(null);
  const [loading, setLoading] = useState(true);
  const router = useRouter();

  useEffect(() => {
    if (!getToken()) {
      setLoading(false);
      return;
    }

    api
      .me()
      .then(setUser)
      .catch(() => clearToken())
      .finally(() => setLoading(false));
  }, []);

  const login = useCallback(
    async (email: string, password: string) => {
      const { token, user } = await api.login(email, password);
      setToken(token);
      setUser(user);
      router.push("/check");
    },
    [router],
  );

  const logout = useCallback(async () => {
    await api.logout().catch(() => undefined);
    clearToken();
    setUser(null);
    router.push("/login");
  }, [router]);

  // Mirrors routes/api.php: Viewer is read-only; Settings is Admin-only.
  const can = useCallback(
    (action: "submit" | "review" | "settings") => {
      if (!user) return false;
      if (action === "settings") return user.roles.includes("Admin");
      return user.roles.some((r) => r === "Admin" || r === "SEO Team Member");
    },
    [user],
  );

  return (
    <AuthContext.Provider value={{ user, loading, login, logout, can }}>
      {children}
    </AuthContext.Provider>
  );
}

export function useAuth() {
  const context = useContext(AuthContext);
  if (!context) throw new Error("useAuth must be used inside AuthProvider");
  return context;
}
