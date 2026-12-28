import React from "react";
import { Navigate } from "react-router-dom";
import { LoadingState } from "./IkramUI";
import { useAuth } from "../context/AuthContext";

export function Protected({ children, roles, allowOutdatedTerms = false }) {
  const { user, loading } = useAuth();
  if (loading) {
    return (
      <div className="min-h-screen bg-ikram-ivory flex items-center justify-center">
        <LoadingState />
      </div>
    );
  }
  if (!user) return <Navigate to="/login" replace />;
  if (roles && !roles.includes(user.role)) return <Navigate to="/" replace />;
  if (user.needs_terms_acceptance && !allowOutdatedTerms) {
    return <Navigate to="/terms" replace />;
  }
  return children;
}
