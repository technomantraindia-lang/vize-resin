import { Routes, Route } from 'react-router-dom';
import ErrorBoundary from './components/ErrorBoundary';
import HomePage from './pages/HomePage';
import ProductDetailPage from './pages/ProductDetailPage';
import CartPage from './pages/CartPage';
import CheckoutPage from './pages/CheckoutPage';
import FlooringSystemsPage from './pages/FlooringSystemsPage';
import ResinsPage from './pages/ResinsPage';
import OurWorkPage from './pages/OurWorkPage';
import TableTopsPage from './pages/TableTopsPage';
import ContactUsPage from './pages/ContactUsPage';
import ColorsPigmentsPage from './pages/ColorsPigmentsPage';
import AccountPage from './pages/AccountPage';
import WorkshopPage from './pages/WorkshopPage';
import PrivacyPolicyPage from './pages/PrivacyPolicyPage';
import TermsPage from './pages/TermsPage';
import RefundPolicyPage from './pages/RefundPolicyPage';
import ShippingPolicyPage from './pages/ShippingPolicyPage';
import { CartProvider } from './context/CartContext';
import { AuthProvider } from './context/AuthContext';
import CartDrawer from './components/CartDrawer';
import AccountModal from './components/AccountModal';
import OfferPopup from './components/OfferPopup';

function App() {
  return (
    <AuthProvider>
      <CartProvider>
        <CartDrawer />
        <AccountModal />
        <OfferPopup />
        <ErrorBoundary>
          <Routes>
          <Route path="/" element={<HomePage />} />
          <Route path="/cart" element={<CartPage />} />
          <Route path="/checkout" element={<CheckoutPage />} />
          <Route path="/account" element={<AccountPage />} />
          <Route path="/login" element={<AccountPage />} />
          <Route path="/orders" element={<AccountPage />} />
          <Route path="/profile" element={<AccountPage />} />
          <Route path="/flooring-systems" element={<FlooringSystemsPage />} />
          <Route path="/flooring-resins" element={<ResinsPage />} />
          <Route path="/resins" element={<ResinsPage />} />
          <Route path="/products" element={<ResinsPage />} />
          <Route path="/product/:id" element={<ProductDetailPage />} />
          <Route path="/products/:id" element={<ProductDetailPage />} />
          <Route path="/product" element={<ProductDetailPage />} />
          <Route path="/casting-art" element={<ResinsPage />} />
          <Route path="/coatings" element={<ResinsPage />} />
          <Route path="/table-tops" element={<TableTopsPage />} />
          <Route path="/colors" element={<ColorsPigmentsPage />} />
          <Route path="/colors-pigments" element={<ColorsPigmentsPage />} />
          <Route path="/colour-chart" element={<ColorsPigmentsPage />} />
          <Route path="/color-chart" element={<ColorsPigmentsPage />} />
          <Route path="/pigments" element={<ColorsPigmentsPage />} />
          <Route path="/workshop" element={<WorkshopPage />} />
          <Route path="/workshops" element={<WorkshopPage />} />
          <Route path="/training" element={<WorkshopPage />} />
          <Route path="/academy" element={<WorkshopPage />} />
          <Route path="/our-work" element={<OurWorkPage />} />
          <Route path="/work" element={<OurWorkPage />} />
          <Route path="/showcase" element={<OurWorkPage />} />
          <Route path="/portfolio" element={<OurWorkPage />} />
          <Route path="/resources" element={<OurWorkPage />} />
          <Route path="/contact" element={<ContactUsPage />} />
          <Route path="/contact-us" element={<ContactUsPage />} />
          <Route path="/support" element={<ContactUsPage />} />
          <Route path="/privacy-policy" element={<PrivacyPolicyPage />} />
          <Route path="/privacy" element={<PrivacyPolicyPage />} />
          <Route path="/terms-conditions" element={<TermsPage />} />
          <Route path="/terms" element={<TermsPage />} />
          <Route path="/terms-of-service" element={<TermsPage />} />
          <Route path="/refund-policy" element={<RefundPolicyPage />} />
          <Route path="/refunds" element={<RefundPolicyPage />} />
          <Route path="/cancellation-policy" element={<RefundPolicyPage />} />
          <Route path="/shipping-policy" element={<ShippingPolicyPage />} />
          <Route path="/shipping" element={<ShippingPolicyPage />} />
          <Route path="/delivery-policy" element={<ShippingPolicyPage />} />
          <Route path="*" element={<HomePage />} />
          </Routes>
        </ErrorBoundary>
      </CartProvider>
    </AuthProvider>
  );
}

export default App;
