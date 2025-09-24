# DV WooCommerce Gateway 🛒

This plugin integrates the DV.net payment gateway with WooCommerce, allowing you to accept payments through the DV.net platform.

---

## 📦 Installation

1.  In the plugin's root directory, run the following command to install the dependencies:

    ```bash
    composer install
    ```

2.  Once the installation is complete, move the entire plugin directory (including the newly created `vendor` directory) to your WordPress `wp-content/plugins/` directory.

---

## ✅ Activation and Configuration

### Enable the Plugin

1.  In your WordPress admin panel, go to **Plugins > Installed Plugins**.
2.  Locate **DV WooCommerce Gateway** in the list and click **Activate**.

### Configure the Payment Gateway

1.  Go to **WooCommerce > Settings > Payments**.
2.  You will see **DV.net Gateway** in the list of available payment methods. Click on it to configure the settings.
3.  Enable the gateway and fill in the following details:
    * **Title:** The title your customers will see during checkout.
    * **Description:** A short description of the payment method.
    * **Merchant Url:** Your DV.net merchant URL.
    * **API Key:** Your DV.net API key.
    * **API Secret:** Your DV.net API secret for webhook validation.
4.  Click **Save changes**.

### ⚙️ Plugin Settings Menu

You can also access the settings directly from the plugins page by clicking the **Settings** link next to the DV WooCommerce Gateway plugin. This will take you to the same configuration page mentioned above.