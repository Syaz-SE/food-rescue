import React from "react";
import { Link } from "react-router-dom";
import { ArrowRight, Utensils, HeartHandshake, Truck, ShieldCheck } from "lucide-react";
import { PublicLayout } from "../components/Layout";
import BrandLogo from "../components/BrandLogo";
import { useLang } from "../context/LangContext";

export default function Landing() {
  const { t } = useLang();

  return (
    <PublicLayout>
      {/* Hero Section */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 pt-12 md:pt-20 pb-16 grid lg:grid-cols-2 gap-12 items-center">
        <div className="space-y-6">
          <div className="inline-flex items-center gap-2.5 px-4 py-1.5 rounded-full bg-ikram-beige text-ikram-deep text-xs sm:text-sm font-medium border border-ikram-sage/60 ikram-nav-font">
            <BrandLogo variant="icon" theme="light" className="h-5 w-5" />
            <span>{t("tagline")}</span>
          </div>

          <h1 className="text-4xl sm:text-5xl lg:text-6xl font-extrabold font-heading tracking-tight text-ikram-deep leading-[1.18]">
            {t("hero_title")}
          </h1>

          <p className="text-base sm:text-lg text-ikram-earth max-w-xl leading-relaxed">
            {t("hero_sub")}
          </p>

          <div className="flex flex-wrap gap-3 pt-2">
            <Link
              to="/register"
              className="ikram-btn-primary ikram-nav-font px-6 py-3.5 text-sm sm:text-base"
              data-testid="hero-get-started"
            >
              <span>{t("share_surplus_cta")}</span>
              <ArrowRight size={18} strokeWidth={1.75} className="rtl:rotate-180" />
            </Link>
            <Link
              to="/login"
              className="ikram-btn-secondary ikram-nav-font px-6 py-3.5 text-sm sm:text-base"
              data-testid="hero-login"
            >
              {t("login")}
            </Link>
          </div>

          <div className="grid grid-cols-3 gap-4 sm:gap-8 pt-6 border-t border-ikram-sage/40 max-w-md">
            <Stat label={t("meals_saved")} value="12,480" />
            <Stat label={t("partners")} value="86" />
            <Stat label={t("cities_active")} value="14" />
          </div>
        </div>

        {/* Official IKRAM Brand Showcase Card */}
        <div className="relative">
          <div className="ikram-card-warm p-8 sm:p-10 shadow-brand-md relative overflow-hidden">
            <div className="flex flex-col items-center text-center space-y-6">
              <BrandLogo
                variant="primary"
                theme="light"
                className="h-28 sm:h-36 w-auto"
              />
              <p className="text-base sm:text-lg font-heading font-bold text-ikram-deep">
                {t("tagline")}
              </p>
              <div className="w-full grid grid-cols-3 gap-3 pt-2">
                <MiniRolePill
                  icon={<Utensils size={18} strokeWidth={1.75} />}
                  label={t("for_restaurants")}
                />
                <MiniRolePill
                  icon={<HeartHandshake size={18} strokeWidth={1.75} />}
                  label={t("for_beneficiaries")}
                />
                <MiniRolePill
                  icon={<Truck size={18} strokeWidth={1.75} />}
                  label={t("for_volunteers")}
                />
              </div>
              <div className="inline-flex items-center gap-2 text-xs text-ikram-earth bg-ikram-ivory/80 border border-ikram-sage/40 rounded-full px-4 py-1.5">
                <ShieldCheck size={15} strokeWidth={1.75} className="text-ikram-olive" />
                <span>{t("terms_and_conditions")}</span>
              </div>
            </div>
          </div>
        </div>
      </section>

      {/* How It Works */}
      <section id="how-it-works" className="bg-ikram-beige/55 border-y border-ikram-sage/35 py-16 md:py-24">
        <div className="max-w-7xl mx-auto px-4 sm:px-6">
          <div className="text-center mb-12 space-y-2">
            <h2 className="text-3xl md:text-4xl font-bold font-heading text-ikram-deep tracking-tight">
              {t("how_it_works")}
            </h2>
            <p className="text-sm sm:text-base text-ikram-earth max-w-2xl mx-auto">
              {t("tagline")}
            </p>
          </div>
          <div className="grid md:grid-cols-3 gap-6">
            <HowCard
              icon={<Utensils size={22} strokeWidth={1.75} />}
              title={t("step_restaurants")}
              desc={t("step_restaurants_d")}
              label={t("for_restaurants")}
            />
            <HowCard
              icon={<HeartHandshake size={22} strokeWidth={1.75} />}
              title={t("step_beneficiaries")}
              desc={t("step_beneficiaries_d")}
              label={t("for_beneficiaries")}
            />
            <HowCard
              icon={<Truck size={22} strokeWidth={1.75} />}
              title={t("step_volunteers")}
              desc={t("step_volunteers_d")}
              label={t("for_volunteers")}
            />
          </div>
        </div>
      </section>

      {/* Deep Olive CTA Banner showcasing official Light Logo on dark surface */}
      <section className="max-w-7xl mx-auto px-4 sm:px-6 py-16 md:py-24">
        <div className="bg-ikram-deep text-ikram-ivory border border-ikram-olive rounded-brand-lg p-8 sm:p-12 md:p-14 text-center shadow-brand-lg space-y-5">
          <BrandLogo variant="compact" theme="dark" className="h-10 mx-auto" />
          <h2 className="text-2xl sm:text-3xl md:text-4xl font-bold font-heading text-ikram-ivory tracking-tight max-w-2xl mx-auto">
            {t("landing_cta")}
          </h2>
          <p className="text-ikram-beige max-w-xl mx-auto text-sm sm:text-base">
            {t("landing_cta_sub")}
          </p>
          <div className="pt-2">
            <Link
              to="/register"
              className="inline-flex items-center gap-2 px-7 py-3.5 rounded-brand bg-ikram-olive hover:bg-ikram-olive-hover text-ikram-ivory border border-ikram-sage/40 font-semibold ikram-nav-font transition-colors"
              data-testid="cta-signup"
            >
              <span>{t("share_surplus_cta")}</span>
              <ArrowRight size={18} strokeWidth={1.75} className="rtl:rotate-180" />
            </Link>
          </div>
        </div>
      </section>
    </PublicLayout>
  );
}

function Stat({ label, value }) {
  return (
    <div>
      <div className="text-2xl font-bold font-heading text-ikram-deep tabular-nums">{value}</div>
      <div className="text-xs text-ikram-earth mt-1">{label}</div>
    </div>
  );
}

function MiniRolePill({ icon, label }) {
  return (
    <div className="rounded-brand bg-ikram-surface border border-ikram-sage/45 p-3 flex flex-col items-center gap-1.5 text-center shadow-brand-sm">
      <span className="text-ikram-olive">{icon}</span>
      <span className="text-[11px] font-medium text-ikram-deep ikram-nav-font leading-tight">
        {label}
      </span>
    </div>
  );
}

function HowCard({ icon, title, desc, label }) {
  return (
    <div className="ikram-card p-7 hover:shadow-brand-md transition-shadow">
      <div className="w-12 h-12 rounded-brand bg-ikram-olive-soft text-ikram-olive border border-ikram-sage/40 flex items-center justify-center mb-5">
        {icon}
      </div>
      <div className="text-xs ikram-nav-font text-ikram-olive font-semibold mb-2">{label}</div>
      <h3 className="text-lg font-bold font-heading text-ikram-deep mb-2">{title}</h3>
      <p className="text-sm text-ikram-earth leading-relaxed">{desc}</p>
    </div>
  );
}
