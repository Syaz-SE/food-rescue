import React from "react";
import ReactDOM from "react-dom/client";
import { BrowserRouter, Routes, Route, Navigate } from "react-router-dom";
import { Toaster } from "sonner";

import { AuthProvider } from "./context/AuthContext";
import { LangProvider } from "./context/LangContext";
import { NotificationProvider } from "./context/NotificationContext";
import { Protected } from "./components/Protected";

import Landing from "./pages/Landing";
import Login from "./pages/Login";
import ForgotPassword from "./pages/ForgotPassword";
import Register from "./pages/Register";
import Browse from "./pages/Browse";
import FoodDetails from "./pages/FoodDetails";
import MyRequests from "./pages/MyRequests";
import RestaurantDashboard from "./pages/RestaurantDashboard";
import VolunteerDashboard from "./pages/VolunteerDashboard";
import AdminDashboard from "./pages/AdminDashboard";
import AdminUsers from "./pages/AdminUsers";
import { AdminBeneficiaries, AdminBeneficiaryDetails } from "./pages/AdminBeneficiaries";
import { AdminDonorDetails, AdminDonorList } from "./pages/AdminDonors";
import { AdminVolunteers, AdminVolunteerDetails } from "./pages/AdminVolunteers";
import AdminMatching from "./pages/AdminMatching";
import AdminFeedback from "./pages/AdminFeedback";
import DonorRegistration, { BeneficiaryApplication, DonorApplication, VolunteerApplication } from "./pages/DonorRegistration";
import Terms from "./pages/Terms";
import Account from "./pages/Account";
import Notifications from "./pages/Notifications";

function App() {
  return (
    <LangProvider>
      <AuthProvider>
        <NotificationProvider>
          <BrowserRouter>
            <Toaster position="top-center" richColors />
            <Routes>
              <Route path="/" element={<Landing />} />
              <Route path="/login" element={<Login />} />
              <Route path="/forgot-password" element={<ForgotPassword />} />
              <Route path="/register" element={<Register />} />
              <Route path="/donor/registration" element={<DonorApplication />} />
              <Route path="/beneficiary/registration" element={<BeneficiaryApplication />} />
              <Route path="/volunteer/registration" element={<VolunteerApplication />} />
              <Route path="/terms" element={<Terms />} />
              <Route path="/account" element={<Protected allowOutdatedTerms><Account /></Protected>} />
              <Route path="/notifications" element={<Protected allowOutdatedTerms><Notifications /></Protected>} />

            <Route path="/browse" element={<Protected roles={["beneficiary"]}><Browse /></Protected>} />
            <Route path="/food/:id" element={<Protected><FoodDetails /></Protected>} />
            <Route path="/my-requests" element={<Protected roles={["beneficiary"]}><MyRequests /></Protected>} />

            <Route path="/restaurant" element={<Protected roles={["restaurant"]}><RestaurantDashboard tab="overview" /></Protected>} />
            <Route path="/restaurant/registration" element={<Protected roles={["restaurant"]} allowOutdatedTerms><DonorRegistration /></Protected>} />
            <Route path="/restaurant/listings" element={<Protected roles={["restaurant"]}><RestaurantDashboard tab="listings" /></Protected>} />
            <Route path="/restaurant/requests" element={<Protected roles={["restaurant"]}><RestaurantDashboard tab="requests" /></Protected>} />

            <Route path="/volunteer" element={<Protected roles={["volunteer"]}><VolunteerDashboard tab="available" /></Protected>} />
            <Route path="/volunteer/mine" element={<Protected roles={["volunteer"]}><VolunteerDashboard tab="mine" /></Protected>} />
            <Route path="/volunteer/history" element={<Protected roles={["volunteer"]}><VolunteerDashboard tab="history" /></Protected>} />

            <Route path="/admin" element={<Protected roles={["admin"]}><AdminDashboard tab="overview" /></Protected>} />
            <Route path="/admin/users" element={<Protected roles={["admin"]}><AdminUsers /></Protected>} />
            <Route path="/admin/beneficiaries" element={<Protected roles={["admin"]}><AdminBeneficiaries /></Protected>} />
            <Route path="/admin/beneficiaries/:id" element={<Protected roles={["admin"]}><AdminBeneficiaryDetails /></Protected>} />
            <Route path="/admin/donors" element={<Protected roles={["admin"]}><AdminDonorList /></Protected>} />
            <Route path="/admin/donors/:id" element={<Protected roles={["admin"]}><AdminDonorDetails /></Protected>} />
            <Route path="/admin/volunteers" element={<Protected roles={["admin"]}><AdminVolunteers /></Protected>} />
            <Route path="/admin/volunteers/:id" element={<Protected roles={["admin"]}><AdminVolunteerDetails /></Protected>} />
            <Route path="/admin/foods" element={<Protected roles={["admin"]}><AdminDashboard tab="foods" /></Protected>} />
            <Route path="/admin/requests" element={<Protected roles={["admin"]}><AdminDashboard tab="requests" /></Protected>} />
            <Route path="/admin/matching" element={<Protected roles={["admin"]}><AdminMatching /></Protected>} />
            <Route path="/admin/deliveries" element={<Protected roles={["admin"]}><AdminDashboard tab="deliveries" /></Protected>} />
            <Route path="/admin/analytics" element={<Protected roles={["admin"]}><AdminDashboard tab="analytics" /></Protected>} />
            <Route path="/admin/feedback" element={<Protected roles={["admin"]}><AdminFeedback /></Protected>} />
              <Route path="*" element={<Navigate to="/" replace />} />
            </Routes>
          </BrowserRouter>
        </NotificationProvider>
      </AuthProvider>
    </LangProvider>
  );
}

ReactDOM.createRoot(document.getElementById("root")).render(
  <React.StrictMode>
    <App />
  </React.StrictMode>
);
