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
const Browse = React.lazy(() => import("./pages/Browse"));
const FoodDetails = React.lazy(() => import("./pages/FoodDetails"));
const MyRequests = React.lazy(() => import("./pages/MyRequests"));
const RestaurantDashboard = React.lazy(() => import("./pages/RestaurantDashboard"));
const VolunteerDashboard = React.lazy(() => import("./pages/VolunteerDashboard"));
const AdminDashboard = React.lazy(() => import("./pages/AdminDashboard"));
const AdminUsers = React.lazy(() => import("./pages/AdminUsers"));
const AdminBeneficiaries = React.lazy(() => import("./pages/AdminBeneficiaries").then((module) => ({ default: module.AdminBeneficiaries })));
const AdminBeneficiaryDetails = React.lazy(() => import("./pages/AdminBeneficiaries").then((module) => ({ default: module.AdminBeneficiaryDetails })));
const AdminDonorDetails = React.lazy(() => import("./pages/AdminDonors").then((module) => ({ default: module.AdminDonorDetails })));
const AdminDonorList = React.lazy(() => import("./pages/AdminDonors").then((module) => ({ default: module.AdminDonorList })));
const AdminVolunteers = React.lazy(() => import("./pages/AdminVolunteers").then((module) => ({ default: module.AdminVolunteers })));
const AdminVolunteerDetails = React.lazy(() => import("./pages/AdminVolunteers").then((module) => ({ default: module.AdminVolunteerDetails })));
const AdminMatching = React.lazy(() => import("./pages/AdminMatching"));
const AdminFeedback = React.lazy(() => import("./pages/AdminFeedback"));
const DonorRegistration = React.lazy(() => import("./pages/DonorRegistration").then((module) => ({ default: module.default })));
const BeneficiaryApplication = React.lazy(() => import("./pages/DonorRegistration").then((module) => ({ default: module.BeneficiaryApplication })));
const DonorApplication = React.lazy(() => import("./pages/DonorRegistration").then((module) => ({ default: module.DonorApplication })));
const VolunteerApplication = React.lazy(() => import("./pages/DonorRegistration").then((module) => ({ default: module.VolunteerApplication })));
const Terms = React.lazy(() => import("./pages/Terms"));
const Account = React.lazy(() => import("./pages/Account"));
const Notifications = React.lazy(() => import("./pages/Notifications"));

function App() {
  return (
    <LangProvider>
      <AuthProvider>
        <NotificationProvider>
          <BrowserRouter>
            <Toaster position="top-center" richColors />
            <React.Suspense fallback={<div role="status" className="p-8 text-center">…</div>}>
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
            </React.Suspense>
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
