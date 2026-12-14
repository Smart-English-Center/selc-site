/* Meta Pixel « PIXEL SELC » — pages publiques uniquement (jamais sur les pages étudiants). */
!function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];s.parentNode.insertBefore(t,s)}(window,document,'script','https://connect.facebook.net/en_US/fbevents.js');
fbq('init','4700437573535341');
fbq('track','PageView');
window.selcPixel=function(ev,data){try{fbq('track',ev,data||{})}catch(e){}};
document.addEventListener('click',function(e){var a=e.target.closest&&e.target.closest('a[href*="wa.me/"]');if(a)selcPixel('Contact',{content_name:'WhatsApp'})},true);
