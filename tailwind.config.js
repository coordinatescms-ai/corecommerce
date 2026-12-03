/** Tailwind CSS 3: the stylesheet of the shop, the admin panel and the plugins is built from the classes found in these files. */
module.exports = {
  content: [
    './themes/**/*.twig',
    './modules/**/*.twig',
    './modules/**/*.php',
    './plugins/**/*.twig',
    './plugins/**/*.php',
    './plugins/**/*.js',
    './src/**/*.php',
    './public/assets/js/**/*.js',
  ],
  // Classes that are put together in code and cannot be found by the scan go here.
  safelist: [],
  theme: { extend: {} },
  plugins: [],
};
